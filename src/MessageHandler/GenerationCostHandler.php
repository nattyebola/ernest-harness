<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Chat\LivePublisher;
use App\Entity\Conversation;
use App\Entity\ModelCall;
use App\Entity\ModelCallKind;
use App\Message\GenerationCostRequested;
use App\OpenRouter\OpenRouterPayloads;
use App\Voice\VoiceTokens;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Replaces the estimated cost of a call with OpenRouter's (GET /api/v1/generation?id=…: data.total_cost,
 * data.provider_name). Not there yet (404) or OpenRouter unreachable: asks again two minutes later, up to
 * GenerationCostRequested::MAX_ATTEMPTS; then the estimate stays, with a warning. Never throws: the async transport
 * retries nothing (max_retries: 0, for the turns).
 *
 * A speech call that read a conversation's answer gets its tokens again from the exact cost (VoiceTokens, at the
 * conversation's model's price; the conversation deleted meanwhile: in proportion to the estimate's). A chat call cut
 * before its last chunk gets its tokens from the generation (data.native_tokens_*: the provider's own count,
 * as usage gives it in an answer). The conversation's page is then told, so that its "$" show the exact cost.
 */
#[AsMessageHandler]
final readonly class GenerationCostHandler
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        #[Target('openrouter.client')]
        private HttpClientInterface $client,
        private MessageBusInterface $bus,
        private VoiceTokens $voiceTokens,
        private LivePublisher $live,
        #[Target('agent')]
        private LoggerInterface $logger,
        private OpenRouterPayloads $payloads,
        #[Autowire(env: 'OPENROUTER_API_KEY')]
        private string $apiKey = '',
    ) {
    }

    public function __invoke(GenerationCostRequested $message): void
    {
        $call = $this->entityManager->find(ModelCall::class, $message->modelCallId);
        if (!$call instanceof ModelCall || !$call->isEstimated()) {
            return;
        }

        try {
            $response = $this->client->request('GET', 'v1/generation', ['query' => ['id' => $message->generation], 'auth_bearer' => $this->apiKey]);
            $data = 200 === $response->getStatusCode() ? $response->toArray()['data'] ?? null : null;
            if (200 === $response->getStatusCode()) {
                $this->payloads->check('GET /generation', $data, $this->shape());
            }
        } catch (ExceptionInterface $e) {
            $this->logger->info('OpenRouter generation {generation} unreadable: {error}', ['generation' => $message->generation, 'error' => $e->getMessage()]);
            $data = null;
        }

        $cost = \is_array($data) ? $data['total_cost'] ?? null : null;
        if (\is_int($cost) || \is_float($cost)) {
            $provider = \is_string($data['provider_name'] ?? null) ? $data['provider_name'] : null;
            $conversationId = $call->getConversationId();
            $conversation = $conversationId instanceof Uuid ? $this->entityManager->find(Conversation::class, $conversationId) : null;
            if (ModelCallKind::Chat === $call->getKind()) {
                $count = static fn (string $key): ?int => \is_int($data['native_tokens_'.$key] ?? null) ? $data['native_tokens_'.$key] : null;
                $call->settle((float) $cost, $provider, $count('prompt'), $count('completion'), $count('cached'));
            } else {
                $call->correctCost((float) $cost, $provider, $this->tokens($call, (float) $cost, $conversation));
            }
            $this->entityManager->flush();
            if ($conversation instanceof Conversation) {
                // The "$" of its bubble and the composer's "Context" (total, share) show the exact cost without a reload.
                $this->live->costChanged($conversation);
            }

            return;
        }

        if ($message->attempt >= GenerationCostRequested::MAX_ATTEMPTS) {
            $this->logger->warning('Exact cost of generation {generation} never came: the estimate stays ({cost} $).', ['generation' => $message->generation, 'cost' => $call->getCost()]);

            return;
        }
        $this->bus->dispatch(new GenerationCostRequested($message->modelCallId, $message->generation, $message->attempt + 1), [new DelayStamp(GenerationCostRequested::DELAY_MS)]);
    }

    /**
     * What the handler reads of a generation's "data" (OpenRouterPayloads); the provider and the token counts may be null.
     */
    private function shape(): Assert\Collection
    {
        $count = new Assert\Type('int');

        return new Assert\Collection(fields: [
            'total_cost' => [new Assert\NotNull(), new Assert\Type('number')],
            'provider_name' => new Assert\Type('string'),
            'native_tokens_prompt' => $count,
            'native_tokens_completion' => $count,
            'native_tokens_cached' => $count,
        ], allowExtraFields: true);
    }

    /**
     * The tokens the exact cost stands for; null: unchanged (a call that read no conversation, an admin's sample).
     */
    private function tokens(ModelCall $call, float $cost, ?Conversation $conversation): ?int
    {
        if (ModelCallKind::Speech !== $call->getKind() || !$call->getConversationId() instanceof Uuid) {
            return null;
        }
        $estimate = $call->getCompletionTokens();
        if ($conversation instanceof Conversation) {
            return $this->voiceTokens->ofSpeech($cost, $conversation->getConnector()) ?? $estimate;
        }

        return null !== $estimate && $call->getCost() > 0 ? (int) round($estimate * $cost / $call->getCost()) : null;
    }
}
