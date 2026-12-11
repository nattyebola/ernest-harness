<?php

declare(strict_types=1);

namespace App\Sandbox;

/**
 * Watches one session's scratch/ for its whole life, between its commands too: a background job (`cmd &`) keeps
 * writing once its command has answered, when nothing else looks. Started next to the session (sandbox/watch.php),
 * outside its jail; ends with it. Plain PHP (runs in the sandbox, under gVisor).
 *
 * Over the quota, the session is killed once scratch/ keeps growing: by more than GROWTH_BYTES since the smallest size
 * read since it went over. Not as soon as it is over: the model must be able to make room in a session over quota
 * (its commands run with writes blocked, Jail::runInSession()), and an empty file still takes a block.
 */
final readonly class SessionWatch
{
    /** Between two readings of scratch/. */
    private const float INTERVAL_SECONDS = 2.0;
    /** How much scratch/ may still grow once over the quota. */
    public const int GROWTH_BYTES = 16 * 1024 * 1024;

    /**
     * @param string $directory the session's directory (pid, quota, stopped)
     * @param int    $pid       the session's outer bwrap: the watch ends with it
     */
    public function __construct(
        private string $directory,
        private string $scratch,
        private int $pid,
    ) {
    }

    public function run(): void
    {
        $floor = null;
        while ($this->sessionAlive()) {
            usleep((int) (self::INTERVAL_SECONDS * 1_000_000));
            $quota = (int) @file_get_contents($this->directory.'/quota');
            $quota = $quota > 0 ? $quota : Jail::MAX_QUOTA;
            if (Jail::usage($this->scratch, $quota) <= $quota) {
                $floor = null;
                continue;
            }
            // Counted further than the quota: how much it grows is what matters now.
            // (An unreadable folder counts as PHP_INT_MAX: the floor stays there, never above.)
            $used = Jail::usage($this->scratch, null === $floor ? \PHP_INT_MAX : min($floor, \PHP_INT_MAX - self::GROWTH_BYTES) + self::GROWTH_BYTES);
            if (null === $floor || $used < $floor) {
                $floor = $used;
                continue;
            }
            if ($used - $floor > self::GROWTH_BYTES) {
                // Read by the command running, if any (Jail::sendToSession()): its result says why.
                @file_put_contents($this->directory.'/stopped', Jail::QUOTA);
                posix_kill($this->pid, 9); // SIGKILL, as Jail::stopSession()

                return;
            }
        }
    }

    /**
     * The same session still: a session stopped then started again in the same directory has another pid.
     */
    private function sessionAlive(): bool
    {
        return (int) @file_get_contents($this->directory.'/pid') === $this->pid && posix_kill($this->pid, 0);
    }
}
