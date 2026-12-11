<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Entity\ModelCall;
use App\Tests\MockOllama;
use App\Tests\UsesConnectors;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Exception\InvalidOptionException;
use Symfony\Component\Console\Tester\CommandTester;

final class AgentPingCommandTest extends KernelTestCase
{
    use UsesConnectors;

    public function testUnknownConnectorListsTheCatalog(): void
    {
        $tester = new CommandTester(new Application(self::bootKernel())->find('agent:ping'));
        $local = self::ollama();
        $paid = self::openRouter();

        $this->expectException(InvalidOptionException::class);
        $this->expectExceptionMessageIsOrContains(\sprintf('Available: %s, %s', $local, $paid));

        $tester->execute(['--connector' => 'inexistant']);
    }

    public function testThePingLeavesNoHistoryButItsCostIsRecorded(): void
    {
        $kernel = self::bootKernel();
        self::ollama();
        $connector = self::openRouter();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        MockOllama::reset();
        MockOllama::$openRouterChat = [MockOllama::openRouterAnswer('Je suis un assistant.', 0.0003)];
        $histories = static fn (): mixed => self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM ai_conversations');
        $before = $histories();

        $tester = new CommandTester(new Application($kernel)->find('agent:ping'));
        $tester->execute(['--connector' => $connector]);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('Je suis un assistant.', $tester->getDisplay());
        self::assertSame($before, $histories(), 'The ping deletes the history the agent stored.');
        self::assertCount(1, $entityManager->getRepository(ModelCall::class)->findAll(), 'The money is spent: the call stays recorded.');
    }
}
