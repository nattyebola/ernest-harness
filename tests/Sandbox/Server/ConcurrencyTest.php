<?php

declare(strict_types=1);

namespace App\Tests\Sandbox\Server;

use PHPUnit\Framework\Attributes\Group;

/**
 * One lock per conversation: commands of two conversations run side by side, those
 * of one conversation one after the other. Starting a jail still takes the sandbox's lock.
 * Runs alone (EXCLUSIVE): it measures durations, and the other test classes keep the sandbox's php -S workers busy (a
 * request then waits for a free one, which doubles a measured duration; debt X4).
 */
#[Group('sandbox')]
final class ConcurrencyTest extends SandboxTestCase
{
    protected const bool EXCLUSIVE = true;

    public function testTwoConversationsRunTheirCommandsSideBySide(): void
    {
        $session = ['session' => true];
        // Started first: what is measured below is the commands, not the starts (which wait for each other).
        $this->bash('true', $session);
        $this->bash('true', [...$session, 'conversation' => $this->other]);

        $start = microtime(true);
        $first = $this->send('sleep 2; echo first', $session);
        $second = $this->send('sleep 2; echo second', [...$session, 'conversation' => $this->other]);
        $results = [$this->decode($first), $this->decode($second)];
        $elapsed = microtime(true) - $start;

        self::assertSame(["first\n", "second\n"], array_column($results, 'stdout'));
        self::assertSame(['continued', 'continued'], array_column($results, 'session'));
        self::assertLessThan(3.5, $elapsed, 'Side by side: about 2 s, not 4.');
    }

    public function testCommandsOfOneConversationWaitForEachOther(): void
    {
        $session = ['session' => true];
        $this->bash('N=0', $session);

        $start = microtime(true);
        $responses = [];
        for ($i = 0; $i < 3; ++$i) {
            $responses[] = $this->send('sleep 0.5; N=$((N + 1)); echo $N', $session);
        }
        $outputs = array_map(fn ($response): string => $this->decode($response)['stdout'], $responses);
        sort($outputs);

        self::assertSame(["1\n", "2\n", "3\n"], $outputs, 'One shell, one command at a time: no command was lost.');
        self::assertGreaterThanOrEqual(1.5, microtime(true) - $start);
    }

    /**
     * Jails started together sometimes failed to set up their network namespace under gVisor (3 out of 90, six at a
     * time): starts still wait for each other, and every one succeeds.
     */
    public function testJailsStartedTogetherAllStart(): void
    {
        $responses = [];
        for ($i = 0; $i < 4; ++$i) {
            $responses[$i] = $this->send(\sprintf('echo %d', $i), ['conversation' => null]);
        }
        $responses[] = $this->send('echo session', ['session' => true]);
        $responses[] = $this->send('echo other', ['session' => true, 'conversation' => $this->other]);

        $outputs = array_map(fn ($response): string => $this->decode($response)['stdout'], $responses);

        self::assertSame(["0\n", "1\n", "2\n", "3\n", "session\n", "other\n"], $outputs);
    }
}
