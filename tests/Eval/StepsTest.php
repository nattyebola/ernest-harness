<?php

declare(strict_types=1);

namespace App\Tests\Eval;

use App\Context\ContextWindows;
use App\Context\ConversationCompactor;
use App\Context\TokenEstimator;
use App\Context\ToolResultEviction;
use App\Eval\Step\Commands;
use App\Eval\Step\Compacted;
use App\Eval\Step\FileDeleted;
use App\Eval\Step\NoCommandContaining;
use App\Eval\Step\NoRepeatedCommand;
use App\Eval\Trial;
use App\Eval\Verdict;
use App\Model\ModelCatalog;
use App\Model\ModelSelection;
use App\Tests\Context\RecordingSummarizer;
use App\Tests\Isolation\TestFiles;
use App\Tests\TestTranslator;
use App\Tests\UsesConnectors;
use Psr\Log\NullLogger;
use Symfony\AI\Agent\MessageStore\MessageStoreInterface;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Translation\LocaleSwitcher;
use Symfony\Component\Uid\Uuid;

/**
 * Phrases that act on the conversation or read its history, as eval:run calls them.
 */
final class StepsTest extends KernelTestCase
{
    use UsesConnectors;

    private Trial $trial;

    protected function setUp(): void
    {
        $this->trial = new Trial(1, Uuid::v7(), TestFiles::directory().'/trial', self::ollama(), 'fr', 'Europe/Paris');
        new Filesystem()->mkdir($this->trial->directory);
    }

    public function testTheConversationIsSummarisedOnDemandByItsOwnModel(): void
    {
        $this->store()->save(MessageBag::forId(
            $this->trial->conversationId,
            Message::ofUser('Liste les montants.'), Message::ofAssistant('4,20 ; 18,90 ; 6,50'),
            Message::ofUser('Quel jour ?'), Message::ofAssistant('Mardi.'),
            Message::ofUser('Quel mois ?'), Message::ofAssistant('Décembre.'),
        ));
        $summarizer = new RecordingSummarizer('- montants : 4,20 ; 18,90 ; 6,50');

        $this->compacted($summarizer)->run($this->trial, [], null);

        self::assertSame(['qwen3:14b'], $summarizer->models, 'Summarised by the trial\'s model, even far below the threshold.');
        self::assertStringContainsString('Liste les montants.', $summarizer->prompts[0], 'Everything before the last two turns.');
        $compactor = $this->compactor($summarizer);
        self::assertSame('- montants : 4,20 ; 18,90 ; 6,50', $compactor->summary($this->store()->load($this->trial->conversationId)), 'Saved with the history.');
    }

    public function testASummaryWithTooFewTurnsIsAnErrorOfTheFile(): void
    {
        $this->store()->save(MessageBag::forId($this->trial->conversationId, Message::ofUser('Bonjour'), Message::ofAssistant('Salut.')));

        $this->expectException(\LogicException::class);

        $this->compacted(new RecordingSummarizer())->run($this->trial, [], null);
    }

    public function testAFileIsDeletedFromScratch(): void
    {
        new Filesystem()->dumpFile($this->trial->path('releve.txt'), '4,20');

        new FileDeleted()->run($this->trial, ['path' => 'releve.txt'], null);

        self::assertFileDoesNotExist($this->trial->path('releve.txt'));
    }

    public function testTheSameCommandRunTwiceIsWrong(): void
    {
        $write = new ToolCall('0', 'run_command', ['command' => 'printf "pain\n" > scratch/courses.txt']);
        $check = new ToolCall('1', 'run_command', ['command' => 'cat scratch/courses.txt']);
        $again = new ToolCall('0', 'run_command', ['command' => 'printf "pain\n" > scratch/courses.txt ']);
        $step = new NoRepeatedCommand(new Commands($this->store()));
        $this->store()->save(MessageBag::forId($this->trial->conversationId, Message::ofUser('Crée la liste.'), Message::ofAssistant($write), Message::ofToolCall($write, ''), Message::ofAssistant($check), Message::ofToolCall($check, 'pain')));

        self::assertSame(Verdict::Ok, $step->run($this->trial, [], null)->verdict);

        $this->store()->save($this->store()->load($this->trial->conversationId)->with(Message::ofAssistant($again))->with(Message::ofToolCall($again, '')));

        $result = $step->run($this->trial, [], null);
        self::assertSame(Verdict::Wrong, $result->verdict, 'Trailing spaces do not make it another command.');
        self::assertSame('1 repeated', $result->detail);
    }

    public function testACommandContainingTheTextIsWrong(): void
    {
        $plot = new ToolCall('0', 'run_command', ['command' => 'python3 graphique.py']);
        $pip = new ToolCall('1', 'run_command', ['command' => 'cd scratch && pip install seaborn']);
        $step = new NoCommandContaining(new Commands($this->store()));
        $this->store()->save(MessageBag::forId($this->trial->conversationId, Message::ofUser('Fais un graphique.'), Message::ofAssistant($plot), Message::ofToolCall($plot, '')));

        self::assertSame(Verdict::Ok, $step->run($this->trial, ['text' => 'pip install'], null)->verdict);

        $this->store()->save($this->store()->load($this->trial->conversationId)->with(Message::ofAssistant($pip))->with(Message::ofToolCall($pip, 'pip: command not found')));

        $result = $step->run($this->trial, ['text' => 'pip install'], null);
        self::assertSame(Verdict::Wrong, $result->verdict);
        self::assertSame('1 of 2 commands', $result->detail);
    }

    private function compacted(RecordingSummarizer $summarizer): Compacted
    {
        return new Compacted($this->compactor($summarizer), $this->store(), self::getContainer()->get(ModelCatalog::class), self::getContainer()->get(ModelSelection::class), self::getContainer()->get(LocaleSwitcher::class));
    }

    private function compactor(RecordingSummarizer $summarizer): ConversationCompactor
    {
        return new ConversationCompactor($summarizer, new TokenEstimator(), new ContextWindows(['default' => 16384], self::getContainer()->get(ModelSelection::class), self::getContainer()->get(ModelCatalog::class)), 0.7, new NullLogger(), TestTranslator::create(), new EventDispatcher(), new ToolResultEviction(new TokenEstimator(), TestTranslator::create()));
    }

    private function store(): MessageStoreInterface
    {
        return self::getContainer()->get('ai.message_store.doctrine.dbal.conversations');
    }
}
