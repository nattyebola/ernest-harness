<?php

declare(strict_types=1);

namespace App\Tests\Chat;

use App\Chat\Guard\AnswerGuard;
use App\Chat\Guard\EmptyAnswer;
use App\Chat\Guard\GuardedTurn;
use App\Chat\Guard\GuardRetry;
use App\Chat\Guard\UndrawableMaps;
use App\Chat\Guard\UndrawableScenes;
use App\Chat\Guard\UngroundedAmounts;
use App\Chat\ModelRoundLogger;
use App\Chat\StopSignal;
use App\Chat\TurnMetricsRecorder;
use App\Chat\TurnOutcome;
use App\Chat\TurnRequest;
use App\Chat\TurnRetry;
use App\Chat\TurnRunner;
use App\Chat\TurnStopped;
use App\Entity\TurnMetrics;
use App\Model\ModelChoice;
use App\OpenRouter\OpenRouterBilling;
use App\Repository\TurnMetricsRepository;
use App\SystemPrompt\SentSystemPrompt;
use App\Tests\UsesConnectors;
use Psr\Log\NullLogger;
use Symfony\AI\Agent\AgentInterface;
use Symfony\AI\Agent\Exception\MaxIterationsExceededException;
use Symfony\AI\Agent\Execution\Execution;
use Symfony\AI\Agent\Execution\ExecutionInterface;
use Symfony\AI\Agent\Execution\Update\Progress;
use Symfony\AI\Agent\Execution\Update\Result as ResultUpdate;
use Symfony\AI\Agent\MessageStore\MessageStoreInterface;
use Symfony\AI\Agent\MockAgent;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\StreamResult;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\TokenUsage\TokenUsage;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Translation\LocaleSwitcher;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * One turn as its callers run it (the worker, agent:chat): what the observer sees and what the result reports.
 * The worker's side (progress, Mercure, failures) is in AgentTurnHandlerTest, the console's in AgentChatCommandTest.
 */
final class TurnRunnerTest extends KernelTestCase
{
    use UsesConnectors;

    private UuidV7 $conversationId;
    private string $connector;

    protected function setUp(): void
    {
        $this->conversationId = Uuid::v7();
        $this->connector = self::ollama();
    }

    public function testATurnWithAToolRoundReportsItsAnswerToolCallsAndTokens(): void
    {
        $observer = new RecordingTurnObserver();
        $agent = $this->toolRoundAgent();

        $result = $this->runner()->run($agent, $this->request('Combien ?'), $observer);

        self::assertSame('fr', (string) $agent, 'The agent runs in the given language.');
        self::assertSame("Je compte. \n\n42 fichiers.", $result->text, 'Every text of the call, in order, a blank line between two model calls.');
        self::assertSame('42 fichiers.', $result->answer, 'Only the last model call\'s text: the final answer.');
        self::assertSame([], $result->retries);
        self::assertSame(1, $result->toolCalls);
        self::assertNotNull($result->usage);
        self::assertSame(2, $result->usage->calls, 'One usage per model call stored by the turn.');
        self::assertSame(1500, $result->usage->promptTokens);
        self::assertSame(['model', 'text:Je compte. ', 'tool:run_command', 'model', 'text:42 fichiers.', 'complete:42 fichiers.'], $observer->events, 'The observer follows the turn in order; the text restarts at each model call.');
        self::assertSame(TurnOutcome::ANSWERED, $result->outcome);

        $metrics = $this->metrics();
        self::assertSame($this->connector, $metrics->getConnector());
        self::assertSame('qwen3:14b', $metrics->getModel(), 'The model of the connector, from the catalogue.');
        self::assertSame(TurnOutcome::ANSWERED, $metrics->getOutcome());
        self::assertSame([2, 1, [], 1500, 25], [$metrics->getModelCalls(), $metrics->getToolCalls(), $metrics->getRetries(), $metrics->getPromptTokens(), $metrics->getCompletionTokens()]);
        self::assertSame($result->durationMs, $metrics->getDurationMs());
        self::assertNull($metrics->getUserId(), 'No account outside the worker.');
        self::assertNull($metrics->getTurnId());
    }

    /**
     * The worker chooses nothing: the turn runs on the request's connector, and the choice is gone once it is over
     * (the next message may be another conversation's).
     */
    public function testTheTurnUsesTheRequestsConnectorWhenNobodyChose(): void
    {
        $choice = self::getContainer()->get(ModelChoice::class);
        $seen = null;
        $agent = new MockAgent(['Combien ?' => static function () use ($choice, &$seen): StreamResult {
            $seen = $choice->connector();

            return self::streamed('Rien.');
        }]);

        $this->runner()->run($agent, $this->request('Combien ?'), new RecordingTurnObserver());

        self::assertSame($this->connector, $seen, 'Chosen during the turn.');
        self::assertNull($choice->connector(), 'Reset after the turn.');
    }

    /**
     * The console and the evals choose first, possibly another model: the runner keeps their choice.
     */
    public function testAChoiceMadeBeforeTheTurnIsKept(): void
    {
        $other = self::openRouter('example/small-coder', ['example-cloud']);
        $choice = self::getContainer()->get(ModelChoice::class);
        $choice->choose($other, 'qwen/qwen4-max', ['alibaba']);

        $this->runner()->run(new MockAgent(['Combien ?' => static fn (): StreamResult => self::streamed('Rien.')]), new TurnRequest($other, $this->conversationId, Message::ofUser('Combien ?'), 0, 'fr', 'Europe/Paris'), new RecordingTurnObserver());

        self::assertSame([$other, 'qwen/qwen4-max', ['alibaba']], [$choice->connector(), $choice->model(), $choice->providers()]);
        self::assertSame('qwen/qwen4-max', $this->metrics()->getModel(), 'The metrics record the model actually called.');
        $choice->reset();
    }

    /**
     * The agent gives up at max_tool_calls: the turn fails, but its figures are recorded before the error reaches
     * the caller, with what it stored until then.
     */
    public function testAFailedTurnIsRecordedWithItsOutcomeThenThrown(): void
    {
        $store = $this->store();
        $id = $this->conversationId;
        $agent = new MockAgent(['Boucle' => static function () use ($store, $id): never {
            $call = new ToolCall('0', 'run_command', ['command' => 'ls']);
            $store->save(MessageBag::forId($id, Message::ofUser('Boucle'), Message::ofAssistant($call), Message::ofToolCall($call, 'a')));

            throw new MaxIterationsExceededException(30);
        }]);

        try {
            $this->runner()->run($agent, $this->request('Boucle'), new RecordingTurnObserver());
            self::fail('The error reaches the caller.');
        } catch (MaxIterationsExceededException) {
        }

        $metrics = $this->metrics();
        self::assertSame(TurnOutcome::TOOL_LIMIT, $metrics->getOutcome());
        self::assertSame([1, 1], [$metrics->getModelCalls(), $metrics->getToolCalls()], 'What the turn stored before failing.');
    }

    /**
     * A stop request when the model asks for a tool cancels the execution before the tool runs. The
     * turn ends with TurnStopped (the caller closes it), its figures recorded as "stopped".
     */
    public function testAStopRequestCancelsTheTurnBeforeTheToolRuns(): void
    {
        $observer = null;
        $observer = new RecordingTurnObserver(static function () use (&$observer): bool {
            \assert($observer instanceof RecordingTurnObserver);

            return \in_array('tool:run_command', $observer->events, true);
        });

        try {
            $this->runner()->run($this->toolRoundAgent(), $this->request('Combien ?'), $observer);
            self::fail('A stopped turn ends with TurnStopped.');
        } catch (TurnStopped) {
        }

        self::assertSame(['model', 'text:Je compte. ', 'tool:run_command'], $observer->events, 'No second model call, no complete text, no guard.');
        self::assertCount(1, $this->store()->load($this->conversationId), 'Only the question: the tool round never ran.');
        self::assertSame(TurnOutcome::STOPPED, $this->metrics()->getOutcome());
    }

    /**
     * Stopped while it waited for its lock: the agent is not even called, the question is not stored.
     */
    public function testATurnStoppedBeforeItStartsSendsNothing(): void
    {
        $agent = new MockAgent(['Combien ?' => static fn (): never => throw new \LogicException('The agent must not be called.')]);

        try {
            $this->runner()->run($agent, $this->request('Combien ?'), new RecordingTurnObserver(static fn (): bool => true));
            self::fail('A stopped turn ends with TurnStopped.');
        } catch (TurnStopped) {
        }

        self::assertCount(0, $this->store()->load($this->conversationId));
        self::assertSame(TurnOutcome::STOPPED, $this->metrics()->getOutcome());
    }

    public function testAnEmptyAnswerIsRetriedOnceAndReported(): void
    {
        $observer = new RecordingTurnObserver();
        $retryPrompt = self::getContainer()->get(TranslatorInterface::class)->trans('agent.retry.empty_answer', domain: 'prompts', locale: 'fr');
        $answers = ['', 'Voici.'];
        $reply = static function () use (&$answers): StreamResult {
            $text = array_shift($answers) ?? 'trop d\'appels';

            return new StreamResult((static function () use ($text) {
                if ('' !== $text) {
                    yield new TextDelta($text);
                }
            })());
        };
        $agent = new MockAgent(['Bonjour' => $reply, $retryPrompt => $reply]);

        $result = $this->runner()->run($agent, $this->request('Bonjour'), $observer);

        self::assertSame(2, $agent->getCallCount(), 'A single retry.');
        $retry = $agent->getCall(1)['messages']->getUserMessage();
        self::assertNotNull($retry);
        self::assertSame(EmptyAnswer::NAME, TurnRetry::guardOf($retry), 'Flagged: the thread shows it as a note.');
        self::assertEquals([new TurnRetry(EmptyAnswer::NAME)], $result->retries);
        self::assertContains('retry:empty_answer', $observer->events);
        self::assertSame('Voici.', $result->answer);
    }

    /** A real turn: an announcement, a command, then a scene whose positions were sent back for awk. */
    public function testABlockAfterAnAnnouncementIsStillABlockForTheGuards(): void
    {
        $scene = "```scene\nsphere: Terre | size 2.75\nsphere: Lune | size 0.68 | orbit Terre 6.25 | period 12.5\n```";

        $result = $this->runner()->run($this->toolRoundAgent($scene), $this->request('Montre-moi la Lune en 3D.'), new RecordingTurnObserver());

        self::assertEquals([], $result->retries);
        self::assertSame($scene, $result->answer);
    }

    /** A real answer: a step of the Rhône named without coordinates, unknown to the atlas. */
    public function testAMapNamingAPlaceTheAtlasDoesNotKnowIsRetriedOnce(): void
    {
        $translator = self::getContainer()->get(TranslatorInterface::class);
        $retryPrompt = $translator->trans('agent.retry.undrawable_maps', [
            'problems' => $translator->trans('agent.retry.map_places', ['places' => 'Seyssel'], 'prompts', 'fr'),
        ], 'prompts', 'fr');
        $agent = new MockAgent([
            'Le Rhône ?' => static fn (): StreamResult => self::streamed("```map\nline: Genève, Seyssel, Lyon | le Rhône\n```"),
            $retryPrompt => static fn (): StreamResult => self::streamed("```map\nline: Genève, Seyssel (45.96, 5.83), Lyon | le Rhône\n```"),
        ]);

        $result = $this->runner()->run($agent, $this->request('Le Rhône ?'), new RecordingTurnObserver());

        self::assertSame(2, $agent->getCallCount(), 'A single retry, its prompt naming the place.');
        self::assertEquals([new TurnRetry(UndrawableMaps::NAME, ['Seyssel'])], $result->retries);
        self::assertStringContainsString('Seyssel (45.96, 5.83)', $result->answer);
    }

    public function testTheGuardsAreWiredByNameInPriorityOrder(): void
    {
        $guards = new \ReflectionProperty(TurnRunner::class, 'guards')->getValue($this->runner());
        \assert(is_iterable($guards));

        self::assertSame(
            [EmptyAnswer::NAME, UngroundedAmounts::NAME, UndrawableMaps::NAME, UndrawableScenes::NAME],
            array_keys(iterator_to_array($guards)),
            'An empty answer has nothing to check: EmptyAnswer first; a map redrawn after a recalculation is checked last.',
        );
    }

    public function testEachGuardRetriesAtMostOnceWithinACommonBudget(): void
    {
        // Three guards that refuse every answer: only the first two get their retry (TurnRunner::MAX_RETRIES).
        $refusing = static fn (string $prompt): AnswerGuard => new readonly class($prompt) implements AnswerGuard {
            public function __construct(private string $prompt)
            {
            }

            public function check(GuardedTurn $turn): GuardRetry
            {
                return new GuardRetry($this->prompt, [$turn->text]);
            }
        };
        $reply = static fn (): StreamResult => new StreamResult((static function () {
            yield new TextDelta('Réponse');
        })());
        $agent = new MockAgent(['Bonjour' => $reply, 'Encore 1' => $reply, 'Encore 2' => $reply, 'Encore 3' => $reply]);
        $observer = new RecordingTurnObserver();

        $result = $this->runner(['first' => $refusing('Encore 1'), 'second' => $refusing('Encore 2'), 'third' => $refusing('Encore 3')])
            ->run($agent, $this->request('Bonjour'), $observer);

        self::assertSame(1 + TurnRunner::MAX_RETRIES, $agent->getCallCount());
        self::assertEquals([new TurnRetry('first', ['Réponse']), new TurnRetry('second', ['Réponse'])], $result->retries);
        self::assertSame(['retry:first', 'retry:second'], array_values(array_filter($observer->events, static fn (string $event): bool => str_starts_with($event, 'retry:'))));
        self::assertSame('second', TurnRetry::guardOf($agent->getCall(2)['messages']->getUserMessage() ?? Message::ofUser('')), 'Each retry message names its guard.');
    }

    /**
     * Like Agent::call with a toolbox: a first model call that says something and runs a command, then the answer.
     * The history is saved before each model call, each answer with the token usage its call reported.
     */
    private function toolRoundAgent(string $answer = '42 fichiers.'): AgentInterface&\Stringable
    {
        return new class($this->store(), self::getContainer()->get(LocaleSwitcher::class), $answer) implements AgentInterface, \Stringable {
            public ?string $locale = null;

            public function __construct(
                private readonly MessageStoreInterface $store,
                private readonly LocaleSwitcher $localeSwitcher,
                private readonly string $answer,
            ) {
            }

            public function call(string|MessageBag|UserMessage $input, array $options = []): ExecutionInterface
            {
                \assert($input instanceof MessageBag);
                $store = $this->store;
                $text = $this->answer;
                $this->locale = $this->localeSwitcher->getLocale();

                return new Execution(static function () use ($input, $store, $text): \Generator {
                    $bag = $store->load($input->getId())->merge($input);
                    $store->save($bag);
                    yield new Progress(Progress::STAGE_MODEL_REQUEST, 'Invoking model.', 'qwen/qwen4-max');
                    yield new Progress(Progress::STAGE_DELTA, '', new TextDelta('Je compte. '));

                    $count = new ToolCall('0', 'run_command', ['command' => 'ls scratch | wc -l']);
                    $announced = Message::ofAssistant('Je compte. ', $count);
                    $announced->getMetadata()->add('token_usage', new TokenUsage(promptTokens: 700, completionTokens: 20));
                    yield new Progress(Progress::STAGE_TOOL_CALL, 'Executing tool "run_command".', $count);
                    $bag = $bag->with($announced)->with(Message::ofToolCall($count, '42'));
                    $store->save($bag);
                    yield new Progress(Progress::STAGE_MODEL_REQUEST, 'Invoking model.', 'qwen/qwen4-max');

                    yield new Progress(Progress::STAGE_DELTA, '', new TextDelta($text));
                    $answer = Message::ofAssistant($text);
                    $answer->getMetadata()->add('token_usage', new TokenUsage(promptTokens: 800, completionTokens: 5));
                    $final = $bag->with($answer);
                    $store->save($final);
                    yield new ResultUpdate(new TextResult($text), static fn (): MessageBag => $final);
                }, true);
            }

            public function getName(): string
            {
                return 'fake';
            }

            public function __toString(): string
            {
                return (string) $this->locale;
            }
        };
    }

    private function request(string $question): TurnRequest
    {
        return new TurnRequest($this->connector, $this->conversationId, Message::ofUser($question), 0, 'fr', 'Europe/Paris');
    }

    /**
     * The single TurnMetrics row of the test's conversation.
     */
    private function metrics(): TurnMetrics
    {
        $rows = self::getContainer()->get(TurnMetricsRepository::class)->findBy(['conversationId' => $this->conversationId]);
        self::assertCount(1, $rows, 'One row per turn.');

        return $rows[0];
    }

    /**
     * @param array<string, AnswerGuard>|null $guards null: the harness's own (the container's runner)
     */
    private function runner(?array $guards = null): TurnRunner
    {
        $container = self::getContainer();
        if (null === $guards) {
            return $container->get(TurnRunner::class);
        }

        return new TurnRunner(
            $this->store(),
            $container->get(LocaleSwitcher::class),
            new ModelRoundLogger(new NullLogger()),
            $container->get(OpenRouterBilling::class),
            $container->get(TurnMetricsRecorder::class),
            $container->get(ClockInterface::class),
            $container->get(ModelChoice::class),
            $container->get(SentSystemPrompt::class),
            $container->get(StopSignal::class),
            new NullLogger(),
            $guards,
        );
    }

    private function store(): MessageStoreInterface
    {
        return self::getContainer()->get('ai.message_store.doctrine.dbal.conversations');
    }

    private static function streamed(string $text): StreamResult
    {
        return new StreamResult((static function () use ($text) {
            yield new TextDelta($text);
        })());
    }
}
