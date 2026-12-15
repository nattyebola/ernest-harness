<?php

declare(strict_types=1);

namespace App\Tests\Context;

use App\Chat\FailedTurn;
use App\Chat\TurnFailure;
use App\Chat\TurnRetry;
use App\Context\Compaction;
use App\Context\ContextWindows;
use App\Context\ConversationCompacted;
use App\Context\ConversationCompactor;
use App\Context\SummaryInjectionInputProcessor;
use App\Context\TokenEstimator;
use App\Context\ToolResultEviction;
use App\Model\ConnectorBackends;
use App\Model\ModelCatalog;
use App\Model\ModelChoice;
use App\Model\ModelSelection;
use App\Repository\ConnectorRepository;
use App\Tests\TestTranslator;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\AI\Agent\Input;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\SystemMessage;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpClient\MockHttpClient;

final class ConversationCompactorTest extends TestCase
{
    /**
     * 3 turns: the 2nd uses a tool whose result is large.
     */
    private function conversation(): MessageBag
    {
        $call = new ToolCall('call_1', 'read_file', ['path' => 'README.md']);

        return new MessageBag(
            Message::ofUser('Que contient le workspace ?'),
            Message::ofAssistant('Un README et un dossier src.'),
            Message::ofUser('Lis le README.'),
            Message::ofAssistant($call),
            Message::ofToolCall($call, str_repeat('Contenu du README. ', 400)),
            Message::ofAssistant('Le README présente un projet de démo.'),
            Message::ofUser('Merci, et le dossier src ?'),
        );
    }

    private function systemPromptSent(Input $input): string
    {
        $system = $input->getMessageBag()->getSystemMessage();
        self::assertNotNull($system);
        $content = $system->getContent();
        self::assertIsString($content);

        return $content;
    }

    private function compactor(RecordingSummarizer $summarizer, int $window = 16384, ?EventDispatcher $dispatcher = null): ConversationCompactor
    {
        return new ConversationCompactor($summarizer, new TokenEstimator(), new ContextWindows(['default' => $window], $this->windowsSelection(), $this->emptyCatalog()), 0.7, new NullLogger(), TestTranslator::create(), $dispatcher ?? new EventDispatcher(), new ToolResultEviction(new TokenEstimator(), TestTranslator::create()));
    }

    public function testNothingHappensBelowThreshold(): void
    {
        $summarizer = new RecordingSummarizer();
        $conversation = $this->conversation();

        self::assertFalse($this->compactor($summarizer)->compactIfNeeded($conversation, 'qwen3:14b'));
        self::assertSame([], $summarizer->prompts, 'No call to the summary model below the threshold.');
        self::assertNull($this->compactor($summarizer)->summary($conversation));
    }

    public function testOverThresholdSummarizesOldTurnsAndKeepsTheLastTwo(): void
    {
        $summarizer = new RecordingSummarizer();
        $compactor = $this->compactor($summarizer, window: 1000);
        $conversation = $this->conversation();

        self::assertTrue($compactor->compactIfNeeded($conversation, 'claude-opus-5-5'));
        self::assertSame(['claude-opus-5-5'], $summarizer->models, 'The summary is written by the conversation\'s model.');

        // Only the 1st turn is summarised; the last 2 turns (including the full tool call) stay as they are.
        $pending = $compactor->pendingMessages($conversation);
        self::assertCount(5, $pending);
        self::assertInstanceOf(UserMessage::class, $pending[0], 'The cut always falls before a user message.');
        self::assertSame('- résumé des vieux tours', $compactor->summary($conversation));
        self::assertCount(7, $conversation, 'The stored history is never rewritten.');
        self::assertSame('claude-opus-5-5', $conversation->getMetadata()->get(ConversationCompactor::MODEL_KEY));
    }

    /**
     * Two guard retries in the turn in progress: they belong to it, and never push its question and its tool rounds,
     * nor the turn before it, into the summary.
     */
    public function testGuardRetriesNeverPushTheCurrentTurnIntoTheSummary(): void
    {
        $compactor = $this->compactor(new RecordingSummarizer(), window: 1000);
        $call = new ToolCall('call_2', 'run_command', ['command' => 'grep -rn Total scratch/']);
        $conversation = new MessageBag(
            Message::ofUser('Que contient le workspace ?'),
            Message::ofAssistant('Un README et un dossier src.'),
            Message::ofUser('Lis le README.'),
            Message::ofAssistant('Le README présente un projet de démo.'),
            Message::ofUser('Quel est le total ?'),
            Message::ofAssistant($call),
            Message::ofToolCall($call, str_repeat('scratch/a.txt:3: Total 1 234.56 ', 200)),
            Message::ofAssistant('Environ 5 000 €.'),
            new TurnRetry('ungrounded_amounts')->message('Calcule avec une commande.'),
            Message::ofAssistant('Toujours environ 5 000 €.'),
            new TurnRetry('undrawable_maps')->message('Corrige la carte.'),
        );

        self::assertTrue($compactor->compactIfNeeded($conversation, 'qwen3:14b'));

        self::assertSame(\array_slice($conversation->getMessages(), 2), $compactor->pendingMessages($conversation), 'The previous turn, then the whole current one: question, tool round, refused answers, retries.');
    }

    public function testRetriesOfAnOlderTurnDoNotCountAsKeptTurns(): void
    {
        $compactor = $this->compactor(new RecordingSummarizer());
        $conversation = new MessageBag(
            Message::ofUser('Que contient le workspace ?'),
            Message::ofAssistant('Un README.'),
            Message::ofUser('Lis le README.'),
            Message::ofAssistant(''),
            new TurnRetry('empty_answer')->message('Continue la tâche.'),
            Message::ofAssistant('Le README présente un projet de démo.'),
            Message::ofUser('Merci, et le dossier src ?'),
        );

        self::assertTrue($compactor->compact($conversation, 'qwen3:14b'));

        self::assertSame(\array_slice($conversation->getMessages(), 2), $compactor->pendingMessages($conversation), 'Two whole turns kept, the retried one from its question.');
    }

    public function testTheSummarizerDoesNotTakeAGuardRetryForTheUser(): void
    {
        $summarizer = new RecordingSummarizer();
        $conversation = new MessageBag(
            Message::ofUser('Lis le README.'),
            Message::ofAssistant(''),
            new TurnRetry('empty_answer')->message('Continue la tâche.'),
            Message::ofAssistant('Un projet de démo.'),
            Message::ofUser('Quel est le total ?'),
            Message::ofAssistant('5 000 €'),
            Message::ofUser('Merci.'),
        );

        self::assertTrue($this->compactor($summarizer)->compact($conversation, 'qwen3:14b'));

        self::assertStringContainsString('User : Lis le README.', $summarizer->prompts[0]);
        self::assertStringContainsString('Harness check : Continue la tâche.', $summarizer->prompts[0]);
    }

    public function testTwoQuestionsAndTheirRetriesLeaveNothingToSummarize(): void
    {
        $summarizer = new RecordingSummarizer();
        $conversation = new MessageBag(
            Message::ofUser('Lis le README.'),
            Message::ofAssistant('Un projet de démo.'),
            Message::ofUser('Quel est le total ?'),
            Message::ofAssistant(''),
            new TurnRetry('empty_answer')->message('Continue la tâche.'),
            Message::ofAssistant('5 000 €'),
            new TurnRetry('ungrounded_amounts')->message('Calcule avec une commande.'),
        );

        self::assertFalse($this->compactor($summarizer)->compact($conversation, 'qwen3:14b'));
        self::assertSame([], $summarizer->prompts);
    }

    public function testManualCompactionReusesTheModelRememberedByTheConversation(): void
    {
        $summarizer = new RecordingSummarizer();
        $compactor = $this->compactor($summarizer);
        $conversation = $this->conversation();

        self::assertFalse($compactor->compact($conversation), 'Without a known model, we do not guess which one to pay for.');
        self::assertSame([], $summarizer->prompts);

        $conversation->getMetadata()->add(ConversationCompactor::MODEL_KEY, 'qwen3:14b');
        self::assertTrue($compactor->compact($conversation));
        self::assertSame(['qwen3:14b'], $summarizer->models);
    }

    public function testSecondCompactionIsIncremental(): void
    {
        $summarizer = new RecordingSummarizer();
        $compactor = $this->compactor($summarizer);
        $conversation = $this->conversation();

        $compactor->compact($conversation, 'qwen3:14b');
        $conversation = $conversation->with(Message::ofAssistant('src contient Hello.php.'))->with(Message::ofUser('Et ensuite ?'));
        self::assertTrue($compactor->compact($conversation, 'qwen3:14b'));

        self::assertCount(2, $summarizer->prompts);
        self::assertStringContainsString("Résumé existant à compléter :\n- résumé des vieux tours", $summarizer->prompts[1]);
        self::assertStringNotContainsString('Que contient le workspace', $summarizer->prompts[1], 'Turns already summarised are not sent again.');
    }

    public function testLongToolResultsAreTruncatedInSummaryPrompt(): void
    {
        $summarizer = new RecordingSummarizer();
        $conversation = $this->conversation()->with(Message::ofAssistant('Voilà.'))->with(Message::ofUser('Dernière question'));

        $this->compactor($summarizer)->compact($conversation, 'qwen3:14b');

        self::assertStringContainsString('… [cut]', $summarizer->prompts[0]);
        self::assertLessThan(2000, mb_strlen($summarizer->prompts[0]));
    }

    /**
     * Real case: the list given to the user goes into the summary, and the model shrinks it to "some amounts were found".
     */
    public function testLastAnswerSurvivesASummaryThatDropsTheResults(): void
    {
        $call = new ToolCall('call_1', 'run_command', ['command' => 'grep', 'args' => ['-rn', 'Total', 'scratch/']]);
        $results = "Voici les totaux :\n- 2023 : 1 234.56\n- 2024 : 7 890.12";
        $conversation = new MessageBag(
            Message::ofUser('Donne-moi les totaux par année.'),
            Message::ofAssistant($call),
            Message::ofToolCall($call, str_repeat('scratch/a.txt:3: Total 1 234.56 ', 200)),
            Message::ofAssistant($results),
            Message::ofUser('Fais la somme.'),
            Message::ofAssistant('Laquelle ?'),
            Message::ofUser('Toutes les années.'),
        );
        $compactor = $this->compactor(new RecordingSummarizer('- des totaux ont été trouvés'));
        $compactor->compact($conversation, 'qwen3:14b');

        self::assertSame($results, $compactor->lastAnswer($conversation), 'Copied verbatim, without going through the model.');

        $input = new Input('qwen3:14b', $conversation->withSystemMessage(Message::forSystem('Tu es un assistant.')));
        new SummaryInjectionInputProcessor($compactor, TestTranslator::create())->processInput($input);
        $system = $this->systemPromptSent($input);

        self::assertStringContainsString('- des totaux ont été trouvés', $system);
        self::assertStringContainsString("## Ta dernière réponse avant le résumé (texte exact, à réutiliser tel quel)\n".$results, $system);
    }

    public function testLastAnswerIsKeptWhenTheNextSliceHasNoText(): void
    {
        $summarizer = new RecordingSummarizer();
        $compactor = $this->compactor($summarizer);
        $conversation = $this->conversation();
        $compactor->compact($conversation, 'qwen3:14b');
        self::assertSame('Un README et un dossier src.', $compactor->lastAnswer($conversation));

        // Next turn without a text answer (tool call alone, then an empty answer), then two new turns.
        $call = new ToolCall('call_2', 'list_files', ['path' => 'src']);
        $conversation = $conversation
            ->with(Message::ofAssistant($call))
            ->with(Message::ofToolCall($call, 'Hello.php'))
            ->with(Message::ofAssistant(''))
            ->with(Message::ofUser('Et ensuite ?'))
            ->with(Message::ofAssistant('Rien d\'autre.'))
            ->with(Message::ofUser('Merci.'));
        self::assertTrue($compactor->compact($conversation, 'qwen3:14b'));

        self::assertSame('Le README présente un projet de démo.', $compactor->lastAnswer($conversation), 'The most recent text answer of the summarised slice.');
    }

    /**
     * The harness's note closing a failed turn (FailedTurn) is not an answer of the model.
     */
    public function testTheNoteClosingAFailedTurnIsNeverTheLastAnswer(): void
    {
        $compactor = $this->compactor(new RecordingSummarizer());
        $closing = Message::ofAssistant('[Note du harness : ce tour s\'est arrêté]');
        $closing->getMetadata()->add(FailedTurn::METADATA_KEY, TurnFailure::FAILED);
        $conversation = new MessageBag(
            Message::ofUser('Que contient le workspace ?'),
            Message::ofAssistant('Un README et un dossier src.'),
            Message::ofUser('Lis le README.'),
            $closing,
            Message::ofUser('Recommence.'),
            Message::ofAssistant('Le README présente un projet de démo.'),
            Message::ofUser('Merci, et le dossier src ?'),
        );

        self::assertTrue($compactor->compact($conversation, 'qwen3:14b'));
        self::assertSame('Un README et un dossier src.', $compactor->lastAnswer($conversation));
    }

    public function testLongLastAnswerIsBounded(): void
    {
        $compactor = $this->compactor(new RecordingSummarizer());
        $conversation = new MessageBag(
            Message::ofUser('Liste tout.'),
            Message::ofAssistant(str_repeat('ligne de résultat ', 1000)),
            Message::ofUser('Et après ?'),
            Message::ofAssistant('Voilà.'),
            Message::ofUser('Merci.'),
        );
        $compactor->compact($conversation, 'qwen3:14b');

        $lastAnswer = (string) $compactor->lastAnswer($conversation);
        self::assertStringEndsWith('… [cut]', $lastAnswer);
        self::assertLessThanOrEqual(2000, mb_strlen($lastAnswer));
    }

    public function testNoLastAnswerSectionWithoutCompaction(): void
    {
        $input = new Input('qwen3:14b', $this->conversation()->withSystemMessage(Message::forSystem('Tu es un assistant.')));
        new SummaryInjectionInputProcessor($this->compactor(new RecordingSummarizer()), TestTranslator::create())->processInput($input);

        self::assertSame('Tu es un assistant.', $this->systemPromptSent($input));
    }

    public function testEachCompactionIsRecordedWhereItHappenedAndAnnounced(): void
    {
        $dispatcher = new EventDispatcher();
        $events = [];
        $dispatcher->addListener(ConversationCompacted::class, static function (ConversationCompacted $event) use (&$events): void {
            $events[] = $event;
        });
        $compactor = $this->compactor(new RecordingSummarizer(), dispatcher: $dispatcher);
        $conversation = $this->conversation();

        $compactor->compact($conversation, 'qwen3:14b');
        $conversation = $conversation->with(Message::ofAssistant('src contient Hello.php.'))->with(Message::ofUser('Et ensuite ?'));
        $compactor->compact($conversation, 'qwen3:14b');

        self::assertEquals([
            new Compaction(7, 2, '- résumé des vieux tours', 'Un README et un dossier src.'),
            new Compaction(9, 4, '- résumé des vieux tours', 'Le README présente un projet de démo.'),
        ], $compactor->history($conversation), 'Position (messages at compaction time), replaced messages, summary and last answer.');
        self::assertCount(2, $events);
        self::assertTrue($events[1]->conversationId->equals($conversation->getId()));
        self::assertEquals($compactor->history($conversation)[1], $events[1]->compaction);
    }

    public function testFailingSummarizerLeavesConversationUntouched(): void
    {
        $compactor = $this->compactor(new RecordingSummarizer(fail: true), window: 1000);
        $conversation = $this->conversation();

        self::assertFalse($compactor->compactIfNeeded($conversation, 'qwen3:14b'));
        self::assertNull($compactor->summary($conversation));
    }

    public function testInjectionSendsSystemPromptSummaryAndPendingMessagesOnly(): void
    {
        $compactor = $this->compactor(new RecordingSummarizer());
        $conversation = $this->conversation();
        $compactor->compact($conversation, 'qwen3:14b');

        // What the SystemPromptInputProcessor produced just before (priority -30).
        $input = new Input('qwen3:14b', $conversation->withSystemMessage(Message::forSystem('Tu es un assistant.')));
        new SummaryInjectionInputProcessor($compactor, TestTranslator::create())->processInput($input);

        $sent = $input->getMessageBag();
        $system = $sent->getMessages()[0];
        self::assertInstanceOf(SystemMessage::class, $system);
        self::assertStringStartsWith('Tu es un assistant.', (string) $system->getContent());
        self::assertStringContainsString('- résumé des vieux tours', (string) $system->getContent());
        self::assertCount(6, $sent, 'System + 5 unsummarised messages.');
        self::assertTrue($sent->getId()->equals($conversation->getId()));
    }

    /**
     * No connector in the catalog: windows come from the configuration only.
     */
    private function emptyCatalog(): ModelCatalog
    {
        return new ModelCatalog(self::createStub(ConnectorRepository::class), new ServiceLocator([]), new ConnectorBackends(new MockHttpClient(), new ArrayAdapter(), new NullLogger()));
    }

    private function windowsSelection(): ModelSelection
    {
        return new ModelSelection(new ModelChoice(), $this->emptyCatalog());
    }
}
