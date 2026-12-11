<?php

declare(strict_types=1);

namespace App\Sandbox;

final readonly class JailResult
{
    /**
     * @param int         $scratchBytes  space scratch/ takes after the command (4 KiB per entry at least), counted until it
     *                                   passes the quota (a lower bound beyond it); 0 without a conversation
     * @param bool        $writesBlocked scratch/ was already over quota: the command ran with a file size limit of 0
     * @param string|null $session       persistent shell only (Jail::runInSession): "started", "continued", or
     *                                   "restarted" (state lost: another timezone, the account's folder replaced, or
     *                                   the conversation's session stopped while idle since its last command, debt X2)
     * @param bool        $sessionEnded  persistent shell only: it is gone after this command (killed for time, output,
     *                                   quota or processes, or the command ran `exit`); the next one starts afresh
     */
    public function __construct(
        public CommandResult $command,
        public int $scratchBytes,
        public int $quotaBytes,
        public bool $writesBlocked,
        public ?string $session = null,
        public bool $sessionEnded = false,
    ) {
    }

    public function quotaExceeded(): bool
    {
        return $this->scratchBytes > $this->quotaBytes;
    }
}
