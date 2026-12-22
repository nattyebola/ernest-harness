<?php

declare(strict_types=1);

namespace App\Tests\SystemPrompt;

use App\Chat\TurnRequest;
use App\Chat\TurnRunner;
use App\Entity\Connector;
use App\Entity\SystemPrompt;
use App\Entity\SystemPromptSetting;
use App\Entity\TurnMetrics;
use App\Repository\ConnectorRepository;
use App\SystemPrompt\SystemPrompts;
use App\Tests\Chat\RecordingTurnObserver;
use App\Tests\MockOllama;
use App\Tests\TestTranslator;
use App\Tests\UsesConnectors;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\AI\Platform\Message\Message;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * Which system prompt the model gets, seen in the request the real agent sends: a turn run by
 * TurnRunner, as the worker runs it, on the Ollama agent (mocked HTTP).
 */
final class SystemPromptOverrideTest extends KernelTestCase
{
    use UsesConnectors;

    protected function setUp(): void
    {
        self::bootKernel();
        MockOllama::reset();
    }

    protected function tearDown(): void
    {
        MockOllama::reset();
        parent::tearDown();
    }

    public function testWithoutOverrideTheModelGetsTheTranslatedDefault(): void
    {
        $connector = self::ollama();

        [$system, $metrics] = $this->turn($connector, 'fr');

        self::assertSame(TestTranslator::create('fr')->trans(SystemPrompts::DEFAULT_KEY, [], 'prompts'), $system, 'symfony/ai\'s own processor, as before.');
        self::assertSame(SystemPrompt::hashOf($system), $metrics->getSystemPrompt());
        self::assertSame($system, $this->entityManager()->find(SystemPrompt::class, $metrics->getSystemPrompt())?->getText(), 'The hash leads back to the text.');
    }

    public function testTheGlobalOverrideReplacesTheDefaultInItsLanguageOnly(): void
    {
        $connector = self::ollama();
        $this->global(['fr' => 'Réponds en trois phrases au plus.', 'en' => '  ']);

        self::assertSame('Réponds en trois phrases au plus.', $this->turn($connector, 'fr')[0]);
        self::assertSame(TestTranslator::create('en')->trans(SystemPrompts::DEFAULT_KEY, [], 'prompts'), $this->turn($connector, 'en')[0], 'A language left blank keeps the default.');
    }

    public function testAConnectorsOverrideWinsOverTheGlobalOneForThatConnectorOnly(): void
    {
        $child = self::ollama();
        $other = self::ollama('gemma4:12b');
        $this->global(['fr' => 'Prompt global.']);
        $this->ofConnector($child, true, ['fr' => 'Prompt du connecteur.']);

        [$system, $metrics] = $this->turn($child, 'fr');

        self::assertSame('Prompt du connecteur.', $system);
        self::assertSame(SystemPrompt::hashOf('Prompt du connecteur.'), $metrics->getSystemPrompt());
        self::assertSame('Prompt global.', $this->turn($other, 'fr')[0]);
    }

    public function testTheMetricsKeepThePromptSentEvenWhenAnAdminChangesItDuringTheTurn(): void
    {
        $connector = self::ollama();
        $this->global(['fr' => 'Prompt du début.']);
        // The admin saves another prompt while the model answers.
        MockOllama::$onRequest = function (string $method, string $url): void {
            if (str_ends_with($url, '/api/chat')) {
                $this->global(['fr' => 'Prompt changé pendant le tour.']);
            }
        };

        [$system, $metrics] = $this->turn($connector, 'fr');

        self::assertSame('Prompt du début.', $system);
        self::assertSame(SystemPrompt::hashOf('Prompt du début.'), $metrics->getSystemPrompt());
    }

    public function testAnUntickedOverrideKeepsItsTextsButDoesNotApply(): void
    {
        $connector = self::ollama();
        $this->global(['fr' => 'Prompt global.']);
        $this->ofConnector($connector, false, ['fr' => 'Mis de côté.']);

        self::assertSame('Prompt global.', $this->turn($connector, 'fr')[0]);
        $this->entityManager()->clear();
        self::assertSame(['fr' => 'Mis de côté.'], self::getContainer()->get(ConnectorRepository::class)->findByKey($connector)?->getSystemPrompt()->getTexts());
    }

    public function testAnOverrideWithoutAnyTextIsRefused(): void
    {
        $connector = new Connector(\App\Model\ConnectorType::Ollama, new \DateTimeImmutable(), 'admin@example.test');

        $this->expectException(\InvalidArgumentException::class);
        $connector->overrideSystemPrompt(true, ['fr' => ' ', 'en' => ''], new \DateTimeImmutable(), 'admin@example.test');
    }

    public function testTheAdditionalInstructionsFollowWhicheverPromptApplies(): void
    {
        $connector = self::ollama();
        $default = TestTranslator::create('fr')->trans(SystemPrompts::DEFAULT_KEY, [], 'prompts');
        $setting = new SystemPromptSetting(new \DateTimeImmutable(), 'admin@example.test');
        $setting->add(['fr' => " Vérifie le niveau dans les programmes.\n", 'en' => ' '], new \DateTimeImmutable(), 'admin@example.test');
        $this->entityManager()->persist($setting);
        $this->entityManager()->flush();

        [$system, $metrics] = $this->turn($connector, 'fr');
        self::assertSame($default."\n\nVérifie le niveau dans les programmes.", $system, 'The default stays Ernest\'s own.');
        self::assertSame(SystemPrompt::hashOf($system), $metrics->getSystemPrompt());
        self::assertSame(TestTranslator::create('en')->trans(SystemPrompts::DEFAULT_KEY, [], 'prompts'), $this->turn($connector, 'en')[0], 'Blank in English: nothing added.');

        $this->global(['fr' => 'Prompt global.']);
        self::assertSame("Prompt global.\n\nVérifie le niveau dans les programmes.", $this->turn($connector, 'fr')[0]);
        $this->ofConnector($connector, true, ['fr' => 'Prompt du connecteur.']);
        self::assertSame("Prompt du connecteur.\n\nVérifie le niveau dans les programmes.", $this->turn($connector, 'fr')[0]);

        // A series freezes them apart: with them, without them, or those a scenario gives instead.
        $prompts = self::getContainer()->get(SystemPrompts::class);
        self::assertTrue($prompts->hasAdditions());
        $choice = self::getContainer()->get(\App\Model\ModelChoice::class);
        $frozen = $prompts->texts($prompts->freeze($connector));
        $additions = $prompts->texts($prompts->freezeAdditions());
        self::assertSame(['fr' => 'Vérifie le niveau dans les programmes.'], $additions);
        try {
            $choice->freezeSystemPrompts($frozen, $additions);
            self::assertSame("Prompt du connecteur.\n\nVérifie le niveau dans les programmes.", $prompts->effective($connector, 'fr'));
            $choice->replaceAdditions(['fr' => 'Demande la classe.']);
            self::assertSame("Prompt du connecteur.\n\nDemande la classe.", $prompts->effective($connector, 'fr'));
            $choice->freezeSystemPrompts($frozen);
            self::assertSame('Prompt du connecteur.', $prompts->effective($connector, 'fr'), 'None, whatever the admins wrote.');
        } finally {
            $choice->reset();
        }
    }

    /** An eval series' frozen prompts: a language it did not freeze gets the current prompt, not the default. */
    public function testALanguageNotFrozenGetsTheCurrentPrompt(): void
    {
        $connector = self::ollama();
        $this->global(['fr' => 'Prompt global.', 'en' => 'Global prompt.']);
        $choice = self::getContainer()->get(\App\Model\ModelChoice::class);
        $choice->freezeSystemPrompts(['fr' => 'Prompt figé.']);
        try {
            self::assertSame('Prompt figé.', self::getContainer()->get(SystemPrompts::class)->effective($connector, 'fr'));
            self::assertSame('Global prompt.', self::getContainer()->get(SystemPrompts::class)->effective($connector, 'en'));
        } finally {
            $choice->reset();
        }
    }

    public function testAPromptIsKeptOnceUnderItsHash(): void
    {
        $prompts = self::getContainer()->get(SystemPrompts::class);

        $hash = $prompts->remember('Un prompt.');

        self::assertSame($hash, $prompts->remember('Un prompt.'));
        self::assertSame(1, $this->entityManager()->getRepository(SystemPrompt::class)->count([]));
        self::assertSame(['fr' => 'Un prompt.'], $prompts->texts(['fr' => $hash, 'en' => str_repeat('0', 64)]), 'A hash not kept is left out.');
    }

    /**
     * @return array{string, TurnMetrics} the system message the model got, the turn's metrics
     */
    private function turn(string $connector, string $locale): array
    {
        $before = \count(MockOllama::$requests);
        MockOllama::$chat = [json_encode(['model' => 'qwen3:14b', 'message' => ['role' => 'assistant', 'content' => 'Bonjour !'], 'done' => true, 'done_reason' => 'stop', 'prompt_eval_count' => 50, 'eval_count' => 3], \JSON_THROW_ON_ERROR)];
        $id = Uuid::v7();
        $container = self::getContainer();

        $container->get(TurnRunner::class)->run($container->get('ai.agent.ollama'), new TurnRequest($connector, $id, Message::ofUser('Bonjour'), 0, $locale, 'Europe/Paris'), new RecordingTurnObserver());

        // This turn's requests only: a test may run several turns.
        $chat = array_values(array_filter(\array_slice(MockOllama::$requests, $before), static fn (array $request): bool => str_ends_with($request['url'], '/api/chat')));
        self::assertCount(1, $chat);
        /** @var array{messages: list<array{role: string, content: string}>} $body */
        $body = json_decode($chat[0]['body'], true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame('system', $body['messages'][0]['role']);
        self::assertCount(1, array_filter($body['messages'], static fn (array $message): bool => 'system' === $message['role']), 'One system message, never two.');
        $metrics = $this->entityManager()->getRepository(TurnMetrics::class)->findOneBy(['conversationId' => $id]);
        self::assertInstanceOf(TurnMetrics::class, $metrics);

        return [$body['messages'][0]['content'], $metrics];
    }

    /**
     * @param array<string, string> $texts
     */
    private function global(array $texts): void
    {
        $setting = $this->entityManager()->getRepository(SystemPromptSetting::class)->findOneBy([]) ?? new SystemPromptSetting(new \DateTimeImmutable(), 'admin@example.test');
        $setting->change(true, $texts, new \DateTimeImmutable(), 'admin@example.test');
        $this->entityManager()->persist($setting);
        $this->entityManager()->flush();
    }

    /**
     * @param array<string, string> $texts
     */
    private function ofConnector(string $key, bool $overridden, array $texts): void
    {
        self::getContainer()->get(ConnectorRepository::class)->findByKey($key)?->overrideSystemPrompt($overridden, $texts, new \DateTimeImmutable(), 'admin@example.test');
        $this->entityManager()->flush();
    }

    private function entityManager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
