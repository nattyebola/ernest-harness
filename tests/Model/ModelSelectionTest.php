<?php

declare(strict_types=1);

namespace App\Tests\Model;

use App\Context\ContextWindows;
use App\Context\Summarizer;
use App\Model\ConnectorInputProcessor;
use App\Model\ModelChoice;
use App\Model\ModelSelection;
use App\Tests\MockOllama;
use App\Tests\UsesConnectors;
use Symfony\AI\Agent\Input;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Which model and providers a call uses: its connector's (ModelChoice names it), or another model chosen for an eval.
 */
final class ModelSelectionTest extends KernelTestCase
{
    use UsesConnectors;

    private ModelChoice $choice;
    private ModelSelection $selection;

    protected function setUp(): void
    {
        self::bootKernel();
        MockOllama::reset();
        $this->choice = self::getContainer()->get(ModelChoice::class);
        $this->selection = self::getContainer()->get(ModelSelection::class);
    }

    protected function tearDown(): void
    {
        $this->choice->reset();
        parent::tearDown();
    }

    public function testNothingIsSelectedOutsideACall(): void
    {
        self::openRouter();

        self::assertNull($this->selection->connector());
        self::assertNull($this->selection->model());
        self::assertSame([], $this->selection->providers());
    }

    public function testTheConnectorsModelAndProviders(): void
    {
        $connector = self::openRouter('example/small-coder', ['example-cloud']);
        $this->choice->choose($connector);

        self::assertSame($connector, $this->selection->connector());
        self::assertSame('example/small-coder', $this->selection->model());
        self::assertSame(['example-cloud'], $this->selection->providers());
    }

    public function testAnotherModelDropsTheConnectorsProvidersUnlessGiven(): void
    {
        $connector = self::openRouter('example/small-coder', ['example-cloud']);

        $this->choice->choose($connector, 'qwen/qwen4-max');
        self::assertSame('qwen/qwen4-max', $this->selection->model());
        self::assertSame([], $this->selection->providers(), 'The pinned provider may not serve the other model: OpenRouter routes.');

        $this->choice->choose($connector, 'qwen/qwen4-max', ['alibaba']);
        self::assertSame(['alibaba'], $this->selection->providers());

        $this->choice->choose($connector, null, ['alibaba']);
        self::assertSame('example/small-coder', $this->selection->model());
        self::assertSame(['alibaba'], $this->selection->providers(), 'Other providers for the connector\'s own model.');
    }

    public function testALocalConnectorHasNoProviders(): void
    {
        $this->choice->choose(self::ollama('gemma4:12b'), null, ['alibaba']);

        self::assertSame('gemma4:12b', $this->selection->model());
        self::assertSame([], $this->selection->providers());
    }

    public function testADeletedConnectorSelectsNothing(): void
    {
        $this->choice->choose('999999');

        self::assertNull($this->selection->model());
        self::assertNull($this->selection->type());
    }

    public function testTheContextWindowIsThePinnedProvidersOne(): void
    {
        $windows = self::getContainer()->get(ContextWindows::class);
        $connector = self::openRouter('qwen/qwen4-max', ['alibaba']);

        // Alibaba serves 262,144 tokens, Example Cloud 131,072: only the pinned provider counts.
        self::assertSame(262144, $windows->of('qwen/qwen4-max'));

        $this->choice->choose($connector, null, ['example-cloud']);
        self::assertSame(131072, $windows->of('qwen/qwen4-max'), 'The current call\'s providers first.');
        self::assertSame(131072, $windows->ofCurrentModel());

        $this->choice->reset();
        self::assertSame(32768, $windows->of('example/small-coder'), 'A model no connector uses: its own window.');
    }

    public function testTheProvidersOutOfReachLeaveTheModelsOwnWindow(): void
    {
        $windows = self::getContainer()->get(ContextWindows::class);
        $connector = self::openRouter('qwen/qwen4-max', ['example-cloud']);
        MockOllama::$openRouterEndpoints = null;

        // Never the harness's small default (16,384), which would compact the turn for nothing.
        $this->choice->choose($connector, null, ['example-cloud']);
        self::assertSame(262144, $windows->of('qwen/qwen4-max'));
    }

    public function testALocalModelNeverAsksOpenRouter(): void
    {
        self::ollama();
        self::ollama('gemma4:12b');
        $windows = self::getContainer()->get(ContextWindows::class);

        self::assertSame(16384, $windows->of('qwen3:14b'));
        self::assertSame(16384, $windows->of('gemma4:12b'), 'The default, OLLAMA_CONTEXT_LENGTH for every Ollama model.');
        self::assertSame([], array_filter(MockOllama::$requests, static fn (array $request): bool => str_contains($request['url'], 'openrouter.ai')));
    }

    public function testTheAgentsCallGoesToTheConnectorsModelAndProvider(): void
    {
        $this->choice->choose(self::openRouter('example/small-coder', ['example-cloud']));
        $input = new Input('openrouter/auto', new MessageBag(Message::ofUser('Bonjour')));

        self::getContainer()->get(ConnectorInputProcessor::class)->processInput($input);

        self::assertSame('example/small-coder', $input->getModel());
        self::assertSame(['order' => ['example-cloud'], 'allow_fallbacks' => false], $input->getOptions()['provider'] ?? null);
    }

    public function testACallWithoutAConnectorIsRefused(): void
    {
        $this->expectException(\LogicException::class);

        self::getContainer()->get(ConnectorInputProcessor::class)->processInput(new Input('qwen3:14b', new MessageBag(Message::ofUser('Bonjour'))));
    }

    public function testTheSummaryGoesToTheSameModelAndProvider(): void
    {
        $this->choice->choose(self::openRouter('example/small-coder', ['example-cloud']));

        try {
            self::getContainer()->get(Summarizer::class)->summarize('example/small-coder', 'Résume.');
        } catch (\Throwable) {
            // The mocked answer is empty: only the request matters here.
        }

        $calls = array_values(array_filter(MockOllama::$requests, static fn (array $request): bool => str_ends_with($request['url'], '/chat/completions')));
        self::assertCount(1, $calls);
        $body = json_decode($calls[0]['body'], true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertSame('example/small-coder', $body['model'] ?? null);
        self::assertSame(['order' => ['example-cloud'], 'allow_fallbacks' => false], $body['provider'] ?? null);
    }
}
