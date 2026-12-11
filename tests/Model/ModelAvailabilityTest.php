<?php

declare(strict_types=1);

namespace App\Tests\Model;

use App\Entity\User;
use App\Model\Connectors;
use App\Model\ConnectorType;
use App\Model\ModelAvailability;
use App\Model\ModelCatalog;
use App\Tests\MockOllama;
use App\Tests\UsesConnectors;
use Symfony\AI\Agent\AgentInterface;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class ModelAvailabilityTest extends KernelTestCase
{
    use UsesConnectors;

    private ModelAvailability $availability;

    protected function setUp(): void
    {
        self::bootKernel();
        MockOllama::reset();
        $this->availability = self::getContainer()->get(ModelAvailability::class);
    }

    /**
     * One agent per chat connector type: each type's agent must exist in ai.yaml, or its connectors cannot answer.
     * Voice connectors have no agent, only a platform.
     */
    public function testEveryConnectorTypeHasItsAgentInAiYaml(): void
    {
        foreach (ConnectorType::cases() as $type) {
            self::assertInstanceOf(PlatformInterface::class, self::getContainer()->get('ai.platform.'.$type->platform()), $type->value);
            if ($type->isVoice()) {
                continue;
            }
            self::assertInstanceOf(AgentInterface::class, self::getContainer()->get('ai.agent.'.$type->agent()), $type->value);
        }
    }

    public function testAVoiceConnectorTypeHasNoAgent(): void
    {
        $this->expectException(\LogicException::class);

        ConnectorType::Speech->agent();
    }

    public function testLocalModelsAreAllowedByDefaultAndOnlineOnesMustBeGranted(): void
    {
        $local = self::ollama();
        $gemma = self::ollama('gemma4:12b');
        $paid = self::openRouter();
        // Just added, no model yet: offered to nobody.
        self::addConnector(ConnectorType::Ollama, null);
        $user = new User();

        self::assertSame([$local, $gemma], $this->availability->availableFor($user));

        $this->availability->setAllowedFor($user, [$paid]);
        self::assertSame([$paid], $this->availability->availableFor($user), 'An explicit decision wins, including to withdraw the local one.');
    }

    public function testDisablingAModelHidesItFromEveryoneWhateverTheirRights(): void
    {
        $local = self::ollama();
        $paid = self::openRouter();
        $user = new User();
        $this->availability->setAllowedFor($user, [$local, $paid]);

        $this->availability->setEnabled($paid, false, 'admin@example.com');

        self::assertFalse($this->availability->isAvailableFor($user, $paid));
        self::assertTrue($this->availability->isAllowedFor($user, $paid), 'The right is kept: it comes back when the model is turned back on.');
        self::assertSame([], MockOllama::$requests, 'Disabling an online model does not touch Ollama.');

        $this->availability->setEnabled($paid, true, 'admin@example.com');
        self::assertTrue($this->availability->isAvailableFor($user, $paid));
    }

    public function testDisablingTheLocalModelUnloadsItFromTheGpu(): void
    {
        $this->availability->setEnabled(self::ollama(), false, 'admin@example.com');

        self::assertCount(1, MockOllama::$requests);
        self::assertSame('POST', MockOllama::$requests[0]['method']);
        self::assertStringEndsWith('/api/generate', MockOllama::$requests[0]['url']);
        self::assertSame(['model' => 'qwen3:14b', 'keep_alive' => 0], json_decode(MockOllama::$requests[0]['body'], true, flags: \JSON_THROW_ON_ERROR));
    }

    /**
     * A stopped Ollama takes the local connectors away, never the OpenRouter ones; the
     * default connector is then the next one that answers.
     */
    public function testAStoppedOllamaTakesAwayTheLocalConnectorsOnly(): void
    {
        $local = self::ollama();
        $paid = self::openRouter();
        $user = new User();
        $this->availability->setAllowedFor($user, [$local, $paid]);
        $connectors = self::getContainer()->get(Connectors::class);
        $catalog = self::getContainer()->get(ModelCatalog::class);
        $connectors->makeDefault($catalog->connector($local), 'admin@example.com');
        self::assertSame($local, $catalog->defaultName());

        self::getContainer()->get('backends.cache')->clear();
        MockOllama::$ollamaDown = true;

        self::assertFalse($this->availability->isEnabled($local));
        self::assertSame([$paid], $this->availability->availableFor($user));
        self::assertSame($paid, $catalog->defaultName(), 'The chosen default does not answer: the next one stands in.');
        self::assertTrue($catalog->connector($local)->isEnabled(), 'The admin\'s switch is untouched: the connector comes back with Ollama.');
    }

    public function testUnknownModelsAreRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->availability->setAllowedFor(new User(), ['gpt-quelconque']);
    }

    public function testADeletedConnectorIsNeitherEnabledNorAvailable(): void
    {
        $user = new User();

        self::assertFalse($this->availability->isEnabled('999999'));
        self::assertFalse($this->availability->isAvailableFor($user, '999999'));
        $this->expectException(\InvalidArgumentException::class);
        $this->availability->setEnabled('999999', false, 'admin@example.com');
    }
}
