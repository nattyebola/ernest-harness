<?php

declare(strict_types=1);

namespace App\Tool;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Stops a conversation's persistent shell in the sandbox (POST /session/stop) as soon as it is of no more use: the end
 * of an eval trial, a deleted conversation, a command running when the user stops the turn. Otherwise it lives 10 minutes after its last command, and a quick series
 * of trials piled them up to the sandbox's limits. A failure is logged, never thrown: the idle timeout
 * stops the shell anyway.
 */
final readonly class SandboxSessions
{
    public function __construct(
        #[Target('sandbox.client')]
        private HttpClientInterface $sandbox,
        #[Target('agent')]
        private LoggerInterface $logger,
    ) {
    }

    public function stop(Uuid $conversation): void
    {
        $this->post($conversation, false);
    }

    /**
     * Kills the conversation's shell without waiting for its running command (the user stopped the turn):
     * the command's own request then answers at once.
     */
    public function interrupt(Uuid $conversation): void
    {
        $this->post($conversation, true);
    }

    private function post(Uuid $conversation, bool $interrupt): void
    {
        try {
            $options = ['json' => ['conversation' => $conversation->toRfc4122()]];
            if ($interrupt) {
                $options['json']['interrupt'] = true;
                // An interruption takes no lock: a sandbox that does not answer quickly will not answer in time.
                $options += ['timeout' => 5, 'max_duration' => 5];
            }
            $status = $this->sandbox->request('POST', '/session/stop', $options)->getStatusCode();
            if (200 !== $status) {
                $this->logger->warning(\sprintf('Sandbox session not stopped (HTTP %d).', $status));
            }
        } catch (ExceptionInterface $e) {
            $this->logger->warning('Sandbox session not stopped: '.$e->getMessage());
        }
    }
}
