<?php

declare(strict_types=1);

namespace App\Command;

use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;

/**
 * Diagnostic: publishes an event on the Mercure hub.
 * Useful later to test the live panel without running the agent.
 */
#[AsCommand(name: 'mercure:ping', description: 'Publishes a test event on the Mercure hub')]
final readonly class MercurePingCommand
{
    public function __construct(
        private HubInterface $hub,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(SymfonyStyle $io, #[Argument(description: 'Target topic')] string $topic = 'diagnostic'): int
    {
        $id = $this->hub->publish(new Update($topic, json_encode(['ping' => true, 'at' => $this->clock->now()->format(\DATE_ATOM)], \JSON_THROW_ON_ERROR)));
        $io->success(\sprintf('Published on "%s" (id %s)', $topic, $id));

        return Command::SUCCESS;
    }
}
