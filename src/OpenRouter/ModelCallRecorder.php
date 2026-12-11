<?php

declare(strict_types=1);

namespace App\OpenRouter;

use App\Chat\CurrentConversation;
use App\Context\PromptOverhead;
use App\Context\SentSize;
use App\Entity\Conversation;
use App\Entity\ModelCall;
use App\Entity\ModelCallKind;
use App\Message\GenerationCostRequested;
use App\Voice\VoiceTokens;
use App\Workspace\WorkspaceScope;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\AI\Platform\Event\ResultConvertedEvent;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Metadata\Metadata;
use Symfony\AI\Platform\Result\Stream\AbstractStreamListener;
use Symfony\AI\Platform\Result\Stream\CompleteEvent;
use Symfony\AI\Platform\Result\Stream\Delta\MetadataDelta;
use Symfony\AI\Platform\Result\Stream\DeltaEvent;
use Symfony\AI\Platform\Result\StreamResult;
use Symfony\AI\Platform\TokenUsage\TokenUsageInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * Records every model call OpenRouter billed (ModelCall), whoever made it: agent rounds in the worker, compaction
 * summaries, console commands. The cost comes from OpenRouterResultConverter (result metadata); a streamed answer
 * only knows it once complete. So a stream's row is written at its first chunk, estimated at 0, with a reading of its
 * generation put off (GenerationCostRequested): its last chunk settles the row, and when the stream was cut before
 * ("Stop", an error), the reading brings the cost and tokens OpenRouter billed.
 *
 * Account and conversation: the ones the worker is processing (CurrentConversation); from the console, no account
 * and the conversation of the WorkspaceScope (agent:chat, eval:run: an eval series' cost is found by conversation).
 *
 * A speech call comes with an estimate only (OpenRouterSpeechResultConverter): its row is marked estimated, and
 * GenerationCostRequested asks the worker to read the exact cost once OpenRouter has it. Reading a conversation's answer
 * (TurnSpeech sets the conversation and the turn read), it also gets the tokens its cost stands for (VoiceTokens).
 * A transcription (Voice\Transcriber) comes with its exact cost, and the tokens it stands for at the input price; its
 * row's id is added to the result's metadata (CALL_ID), so that the text, once sent, brings its cost to its turn.
 */
#[AsEventListener]
final readonly class ModelCallRecorder
{
    /** Result metadata: the id of the ModelCall row recorded for a call that is not streamed. */
    public const string CALL_ID = 'model_call';

    public function __construct(
        private EntityManagerInterface $entityManager,
        private CurrentConversation $current,
        private WorkspaceScope $workspaceScope,
        private ClockInterface $clock,
        #[Target('agent')]
        private LoggerInterface $logger,
        private MessageBusInterface $bus,
        private VoiceTokens $voiceTokens,
        private PromptOverhead $overhead,
    ) {
    }

    public function __invoke(ResultConvertedEvent $event): void
    {
        $result = $event->getResult();
        $model = $event->getModel()->getName();
        // A chat call's size as sent, next to the tokens counted for it (TokenCalibration); a voice call's input is no bag.
        $input = $event->getInput();
        // Tools only if the call carried them: a summary (PlatformSummarizer) sends none.
        $sent = $input instanceof MessageBag ? SentSize::of($input, isset($event->getOptions()['tools']) ? $this->overhead->tools() : '') : null;

        if ($result instanceof StreamResult) {
            $result->addListener(new class(fn (array $started): ?int => $this->begin($model, $started, $sent), fn (Metadata $metadata, ?int $id): ?int => $this->record($model, $metadata, $id, $sent)) extends AbstractStreamListener {
                /** The row written at the first chunk: the last one settles it. */
                private ?int $id = null;

                /**
                 * @param \Closure(array<mixed>): ?int   $begin
                 * @param \Closure(Metadata, ?int): ?int $record
                 */
                public function __construct(private readonly \Closure $begin, private readonly \Closure $record)
                {
                }

                public function onDelta(DeltaEvent $event): void
                {
                    $delta = $event->getDelta();
                    if (null === $this->id && $delta instanceof MetadataDelta && OpenRouterResultConverter::STARTED === $delta->getKey() && \is_array($delta->getValue())) {
                        $this->id = ($this->begin)($delta->getValue());
                    }
                }

                public function onComplete(CompleteEvent $event): void
                {
                    ($this->record)($event->getResult()->getMetadata(), $this->id);
                }
            });

            return;
        }

        $id = $this->record($model, $result->getMetadata(), null, $sent);
        if (null !== $id) {
            $result->getMetadata()->add(self::CALL_ID, $id);
        }
    }

    /**
     * The row of a stream that just started, estimated at 0 until its last chunk; GenerationCostRequested reads its
     * generation later, in case the stream never gets there.
     *
     * @param array<mixed> $started OpenRouterResultConverter::STARTED
     *
     * @return ?int the row's id; null when nothing was recorded
     */
    private function begin(string $model, array $started, ?SentSize $sent): ?int
    {
        $generation = $started['generation'] ?? null;
        if (!\is_string($generation)) {
            return null;
        }
        $conversation = $this->current->get();
        try {
            $this->entityManager->persist($call = new ModelCall(
                createdAt: $this->clock->now(),
                model: $model,
                cost: 0.0,
                userId: $this->current->owner()?->getId(),
                conversationId: $conversation?->getId() ?? $this->workspaceScope->conversationId(),
                provider: \is_string($started['provider'] ?? null) ? $started['provider'] : null,
                generation: $generation,
                turnId: $conversation instanceof Conversation ? $this->current->turnId() : null,
                estimated: true,
                sentChars: $sent?->chars,
                attachmentTokens: $sent?->attachmentTokens,
            ));
            $this->entityManager->flush();
            $this->bus->dispatch(new GenerationCostRequested((int) $call->getId(), $generation), [new DelayStamp(GenerationCostRequested::CHAT_DELAY_MS)]);

            return $call->getId();
        } catch (\Throwable $e) {
            // Its last chunk still records it (record() without a row to settle).
            $this->logger->warning('Model call not recorded at its start ({model}): {error}', ['model' => $model, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * @param ?int $started the row begin() wrote for this stream, settled here
     *
     * @return ?int the row's id; null when nothing was recorded
     */
    private function record(string $model, Metadata $metadata, ?int $started = null, ?SentSize $sent = null): ?int
    {
        $billing = $metadata->get(OpenRouterResultConverter::METADATA);
        if (!\is_array($billing) || !\is_float($billing['cost'] ?? null)) {
            // No cost in the last chunk: the reading put off by begin() brings it.
            return $started;
        }
        $usage = $metadata->get('token_usage');
        $usage = $usage instanceof TokenUsageInterface ? $usage : null;
        $row = null === $started ? null : $this->entityManager->find(ModelCall::class, $started);
        if ($row instanceof ModelCall) {
            try {
                $row->settle($billing['cost'], \is_string($billing['provider'] ?? null) ? $billing['provider'] : null, $usage?->getPromptTokens(), $usage?->getCompletionTokens(), $usage?->getCachedTokens());
                $this->entityManager->flush();
            } catch (\Throwable $e) {
                $this->logger->warning('Model call {id} not settled ({cost} $): {error}', ['id' => $started, 'cost' => $billing['cost'], 'error' => $e->getMessage()]);
            }

            return $started;
        }
        $conversation = $this->current->get();
        $estimated = true === ($billing['estimated'] ?? false);
        $kind = match (true) {
            true === ($billing['speech'] ?? false) => ModelCallKind::Speech,
            true === ($billing['transcription'] ?? false) => ModelCallKind::Transcription,
            default => ModelCallKind::Chat,
        };
        // A voice call's tokens: its cost at the price of the conversation's model (or of the one chosen for it).
        $connector = $this->current->connector();
        $generation = \is_string($billing['generation'] ?? null) ? $billing['generation'] : null;

        try {
            $this->entityManager->persist($call = new ModelCall(
                createdAt: $this->clock->now(),
                model: $model,
                cost: $billing['cost'],
                userId: $this->current->owner()?->getId(),
                // From the console (agent:chat, eval:run): the conversation it works in, without an account.
                conversationId: $conversation?->getId() ?? $this->workspaceScope->conversationId(),
                provider: \is_string($billing['provider'] ?? null) ? $billing['provider'] : null,
                promptTokens: ModelCallKind::Transcription === $kind
                    ? (null === $connector ? null : $this->voiceTokens->ofTranscription($billing['cost'], $connector))
                    : $usage?->getPromptTokens(),
                completionTokens: ModelCallKind::Speech === $kind
                    ? ($conversation instanceof Conversation ? $this->voiceTokens->ofSpeech($billing['cost'], $conversation->getConnector()) : null)
                    : $usage?->getCompletionTokens(),
                cachedTokens: $usage?->getCachedTokens(),
                generation: $generation,
                turnId: $conversation instanceof Conversation ? $this->current->turnId() : null,
                estimated: $estimated,
                kind: $kind,
                sentChars: ModelCallKind::Chat === $kind ? $sent?->chars : null,
                attachmentTokens: ModelCallKind::Chat === $kind ? $sent?->attachmentTokens : null,
            ));
            $this->entityManager->flush();
            if ($estimated && null !== $generation) {
                $this->bus->dispatch(new GenerationCostRequested((int) $call->getId(), $generation), [new DelayStamp(GenerationCostRequested::DELAY_MS)]);
            } elseif ($estimated) {
                // Nothing to ask OpenRouter with: the estimate stays, said here rather than silently.
                $this->logger->warning('Speech call {id} keeps its estimated cost ({cost} $): OpenRouter sent no generation id.', ['id' => $call->getId(), 'cost' => $billing['cost']]);
            }

            return $call->getId();
        } catch (\Throwable $e) {
            // A missing record must never break a turn: the money is spent anyway, OpenRouter keeps the truth.
            $this->logger->warning('Model call not recorded ({model}, {cost} $): {error}', ['model' => $model, 'cost' => $billing['cost'], 'error' => $e->getMessage()]);

            return null;
        }
    }
}
