<?php

declare(strict_types=1);

namespace App\Tests\Context;

use App\Context\ContextWindows;
use App\Context\MessageText;
use App\Context\TokenEstimator;
use App\Context\ToolResultEviction;
use App\Context\ToolResultEvictionListener;
use App\Model\ConnectorBackends;
use App\Model\ModelCatalog;
use App\Model\ModelChoice;
use App\Model\ModelSelection;
use App\Repository\ConnectorRepository;
use App\Tests\TestTranslator;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\AI\Platform\Event\InvocationEvent;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\ToolCallMessage;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpClient\MockHttpClient;

final class ToolResultEvictionTest extends TestCase
{
    /**
     * A turn like the real case: extraction, big grep, then a last call the model needs now.
     */
    private function turn(): MessageBag
    {
        $extract = new ToolCall('0', 'run_command', ['command' => 'extract', 'args' => ['FDP.zip']]);
        $grep = new ToolCall('1', 'run_command', ['command' => 'grep', 'args' => ['-rni', 'brut', 'scratch/FDP-txt']]);
        $awk = new ToolCall('2', 'run_command', ['command' => 'awk', 'args' => ['{ s += $NF } END { print s }', 'scratch/FDP-txt']]);

        return new MessageBag(
            Message::forSystem('Tu es un assistant.'),
            Message::ofUser('Mon salaire brut par année ?'),
            Message::ofAssistant($extract),
            Message::ofToolCall($extract, str_repeat('scratch/FDP/2025/bulletin.pdf ', 40)),
            Message::ofAssistant($grep),
            Message::ofToolCall($grep, str_repeat('Salaire brut  3 237,00 ', 2000)),
            Message::ofAssistant($awk),
            Message::ofToolCall($awk, str_repeat('2025 38 844.00 ', 300)),
        );
    }

    private function eviction(): ToolResultEviction
    {
        return new ToolResultEviction(new TokenEstimator(), TestTranslator::create());
    }

    public function testOldestToolResultsAreClearedUntilTheTurnFitsTheLastRoundNever(): void
    {
        $messages = $this->turn()->getMessages();
        $fitted = $this->eviction()->fit($messages, 3000);

        self::assertStringContainsString('[Résultat de run_command {"command":"extract"', MessageText::of($fitted[3]), 'From oldest to newest.');
        $grep = $fitted[5];
        self::assertInstanceOf(ToolCallMessage::class, $grep);
        self::assertStringContainsString('[Résultat de run_command {"command":"grep"', MessageText::of($grep));
        self::assertStringContainsString('effacé pour libérer le contexte (46000 caractères)', MessageText::of($grep));
        self::assertSame('1', $grep->getToolCall()->getId(), 'Same call: Anthropic requires each result to answer its tool_use.');
        self::assertSame($messages[7], $fitted[7], 'The last batch stays whole: the model is using it now.');
        self::assertLessThanOrEqual(3000, new TokenEstimator()->estimate($fitted));
        self::assertStringContainsString('Salaire brut', MessageText::of($messages[5]), 'The original is not modified.');
    }

    public function testNothingChangesBelowTheLimit(): void
    {
        $messages = $this->turn()->getMessages();

        self::assertSame($messages, $this->eviction()->fit($messages, 100_000));
    }

    public function testTheListenerFitsEveryModelCallToItsWindow(): void
    {
        $windows = new ContextWindows(['qwen3:14b' => 16384, 'default' => 16384], $this->windowsSelection(), $this->emptyCatalog());
        $listener = new ToolResultEvictionListener($this->eviction(), $windows, 0.7, new NullLogger());
        $bag = $this->turn();
        $bag->getMetadata()->add('locale', 'fr');

        $event = new InvocationEvent(new Model('qwen3:14b'), $bag);
        $listener($event);

        $sent = $event->getInput();
        self::assertInstanceOf(MessageBag::class, $sent);
        self::assertNotSame($bag, $sent);
        self::assertTrue($sent->getId()->equals($bag->getId()));
        self::assertSame('fr', $sent->getMetadata()->get('locale'));
        self::assertLessThanOrEqual((int) (16384 * 0.7), new TokenEstimator()->estimate($sent->getMessages()));
        self::assertCount(8, $bag, 'The original bag (the one the store saves) is intact.');
        self::assertStringContainsString('Salaire brut', MessageText::of($bag->getMessages()[5]));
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
