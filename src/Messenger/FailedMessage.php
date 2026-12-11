<?php

declare(strict_types=1);

namespace App\Messenger;

/**
 * A message of the "failed" transport as the admin section "Failures" shows it: what failed, where it came from, when and
 * why. Never the message's content: an AgentTurn carries the question, which stays reserved to its account.
 */
final readonly class FailedMessage
{
    /**
     * @param string|null                                                   $type      the message's short class name ("AgentTurn"), null when it can no longer be decoded
     * @param list<array{class: string, message: string, location: string}> $causes    the exceptions it wrapped, outermost first
     * @param string|null                                                   $transport the transport it was consumed from ("async", "background")
     */
    public function __construct(
        public string $id,
        public ?string $type,
        public ?string $transport,
        public ?\DateTimeImmutable $failedAt,
        public ?string $errorClass,
        public string $errorMessage,
        public ?string $location,
        public array $causes = [],
    ) {
    }
}
