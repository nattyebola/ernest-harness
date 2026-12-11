<?php

declare(strict_types=1);

namespace App\Tests\Model;

use App\Entity\Connector;
use App\Entity\User;
use App\Model\Connectors;
use App\Model\ConnectorType;
use App\Model\ModelCatalog;
use App\Repository\ConnectorRepository;
use App\Tests\MockOllama;
use App\Tests\UsesConnectors;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * What an admin does with the connectors (page "Models"), through the service the pages call.
 */
final class ConnectorsTest extends KernelTestCase
{
    use UsesConnectors;

    private Connectors $connectors;
    private ModelCatalog $catalog;

    protected function setUp(): void
    {
        self::bootKernel();
        MockOllama::reset();
        $this->connectors = self::getContainer()->get(Connectors::class);
        $this->catalog = self::getContainer()->get(ModelCatalog::class);
    }

    public function testANewConnectorIsOfferedOnlyOnceItHasAModel(): void
    {
        $connector = $this->connectors->add(ConnectorType::OpenRouter, 'admin@example.com');

        self::assertFalse($this->catalog->has($connector->getKey()));
        self::assertSame([], $this->catalog->names());

        $this->connectors->chooseOpenRouter($connector, 'example/small-coder', 'example-cloud', 'root@example.com');

        self::assertSame([$connector->getKey()], $this->catalog->names());
        self::assertSame('example/small-coder', $this->catalog->modelOf($connector->getKey()));
        self::assertSame(['example-cloud'], $this->catalog->providersOf($connector->getKey()));
        self::assertSame('example/small-coder · example-cloud', $this->catalog->labelOf($connector->getKey()));
        self::assertSame('open_router', $this->catalog->agentOf($connector->getKey()));
        self::assertFalse($this->catalog->isLocal($connector->getKey()));
        self::assertSame('root@example.com', $connector->getUpdatedBy());
    }

    public function testAPseudonymReplacesTheModelNameForUsersOnly(): void
    {
        $key = self::openRouter('example/small-coder', ['example-cloud']);
        $connector = self::getContainer()->get(ConnectorRepository::class)->findByKey($key);
        self::assertInstanceOf(Connector::class, $connector);

        self::assertNull($this->connectors->rename($connector, '  Robot malin  ', 'root@example.com'));

        self::assertSame('Robot malin', $connector->getPseudonym(), 'Trimmed.');
        self::assertSame('Robot malin', $this->catalog->labelOf($key));
        self::assertSame('Robot malin (example/small-coder · example-cloud)', $this->catalog->adminLabelOf($key));
        self::assertSame('root@example.com', $connector->getUpdatedBy());

        self::assertNull($this->connectors->rename($connector, '   ', 'root@example.com'));
        self::assertNull($connector->getPseudonym(), 'Blank: the technical name again.');
        self::assertSame('example/small-coder · example-cloud', $this->catalog->labelOf($key));
        self::assertSame('example/small-coder · example-cloud', $this->catalog->adminLabelOf($key));
    }

    public function testAPseudonymIsAtMostFortyCharacters(): void
    {
        $connector = self::getContainer()->get(ConnectorRepository::class)->findByKey(self::ollama());
        self::assertInstanceOf(Connector::class, $connector);

        // Characters, not bytes: 40 accented letters fit.
        self::assertNull($this->connectors->rename($connector, str_repeat('é', 40), 'admin@example.com'));
        self::assertSame(Connectors::PSEUDONYM_TOO_LONG, $this->connectors->rename($connector, str_repeat('é', 41), 'admin@example.com'));
        self::assertSame(str_repeat('é', 40), $connector->getPseudonym(), 'A refusal keeps the former one.');
        // Code points, as a VARCHAR counts them: 14 graphemes "woman technologist" (woman, ZWJ, laptop) are 42.
        self::assertSame(Connectors::PSEUDONYM_TOO_LONG, $this->connectors->rename($connector, str_repeat("\u{1F469}\u{200D}\u{1F4BB}", 14), 'admin@example.com'));
    }

    public function testTwoChatConnectorsNeverShareAPseudonym(): void
    {
        $repository = self::getContainer()->get(ConnectorRepository::class);
        $first = $repository->findByKey(self::ollama());
        $second = $repository->findByKey(self::openRouter());
        self::assertInstanceOf(Connector::class, $first);
        self::assertInstanceOf(Connector::class, $second);
        self::assertNull($this->connectors->rename($first, 'Robot', 'admin@example.com'));

        self::assertSame(Connectors::PSEUDONYM_TAKEN, $this->connectors->rename($second, 'robot', 'admin@example.com'), 'Case ignored.');
        self::assertNull($second->getPseudonym());
        self::assertNull($this->connectors->rename($first, 'ROBOT', 'admin@example.com'), 'Its own pseudonym, written otherwise.');
        self::assertSame('ROBOT', $first->getPseudonym());
    }

    public function testAVoiceConnectorHasNoPseudonym(): void
    {
        $connector = self::getContainer()->get(EntityManagerInterface::class)->find(Connector::class, (int) self::addConnector(ConnectorType::Speech, 'example/voice'));
        self::assertInstanceOf(Connector::class, $connector);

        $this->expectException(\InvalidArgumentException::class);
        $this->connectors->rename($connector, 'Marie', 'admin@example.com');
    }

    public function testAProviderOrAModelWithoutToolsIsRefused(): void
    {
        $connector = $this->connectors->add(ConnectorType::OpenRouter, 'admin@example.com');

        foreach ([['qwen/qwen4-max', 'example-cloud'], ['example/video-maker', 'example-cloud'], ['example/nowhere', 'alibaba']] as [$model, $provider]) {
            try {
                $this->connectors->chooseOpenRouter($connector, $model, $provider, 'admin@example.com');
                self::fail(\sprintf('%s at %s must be refused.', $model, $provider));
            } catch (\InvalidArgumentException) {
            }
        }

        self::assertNull($connector->getModel());
    }

    public function testAnOllamaConnectorCannotTakeAnOpenRouterModel(): void
    {
        $connector = $this->connectors->add(ConnectorType::Ollama, 'admin@example.com');

        $this->expectException(\InvalidArgumentException::class);
        $this->connectors->chooseOpenRouter($connector, 'example/small-coder', 'example-cloud', 'admin@example.com');
    }

    public function testDeletingAConnectorTakesItsModelOutOfTheCatalog(): void
    {
        $key = self::ollama();
        $other = self::openRouter();
        $connector = self::getContainer()->get(ConnectorRepository::class)->findByKey($key);
        self::assertInstanceOf(Connector::class, $connector);

        $this->connectors->delete($connector);

        self::assertFalse($this->catalog->has($key));
        self::assertSame([$other], $this->catalog->names());
        self::assertSame($other, $this->catalog->defaultName());
    }

    public function testNoAccountKeepsARightToADeletedConnector(): void
    {
        $key = self::openRouter();
        $other = self::ollama();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $member = new User();
        $member->setEmail('member@example.test');
        $member->setPassword('unused');
        $member->setModelAccess([$key => true, $other => true]);
        $entityManager->persist($member);
        $entityManager->flush();
        $connector = self::getContainer()->get(ConnectorRepository::class)->findByKey($key);
        self::assertInstanceOf(Connector::class, $connector);

        $this->connectors->delete($connector);

        $entityManager->clear();
        $member = $entityManager->getRepository(User::class)->findOneBy(['email' => 'member@example.test']);
        self::assertInstanceOf(User::class, $member);
        self::assertNull($member->modelAccess($key), 'A later connector given the same key is not granted by it.');
        self::assertTrue($member->modelAccess($other));
    }

    public function testTheConsolesDefaultIsTheFirstOpenRouterConnector(): void
    {
        $none = $this->catalog->defaultName();
        $local = self::ollama();
        $withoutOpenRouter = $this->catalog->defaultName();
        $paid = self::openRouter();
        $withOpenRouter = $this->catalog->defaultName();

        self::assertNull($none);
        self::assertSame($local, $withoutOpenRouter, 'Without OpenRouter: the first connector.');
        self::assertSame($paid, $withOpenRouter);
        self::assertSame([$local], $this->catalog->names(ConnectorType::Ollama));
    }
}
