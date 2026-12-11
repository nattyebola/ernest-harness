<?php

declare(strict_types=1);

namespace App\Sandbox;

final readonly class CommandResult
{
    public function __construct(
        public int $exitCode,
        public string $stdout,
        public string $stderr,
        public bool $truncated,
        public bool $timedOut,
        // Killed because the caller's watch asked for it, with the watch's reason (Jail: QUOTA, PROCESSES); null otherwise.
        public ?string $stoppedBy = null,
    ) {
    }
}
