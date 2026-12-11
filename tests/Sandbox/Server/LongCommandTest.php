<?php

declare(strict_types=1);

namespace App\Tests\Sandbox\Server;

use App\Sandbox\Jail;
use PHPUnit\Framework\Attributes\Group;

/**
 * A command that reaches the sandbox's time limit (Jail::MAX_TIMEOUT, 30 s). php -S's own 30 s (max_execution_time)
 * must not kill the request first: that gives an HTML fatal error instead of "timed out", and leaves the conversation's
 * lock kept by the session, so that every later command and its stop fail. A class of its own: ParaTest runs it beside the
 * others.
 *
 * The command sleeps 70 s (under Jail::REQUEST_SECONDS) and must answer well before: under the parallel QA, stopping the
 * jail after its 30 s took up to 13 s more (43 s measured), so a 40 s sleep left no margin.
 */
#[Group('sandbox')]
final class LongCommandTest extends SandboxTestCase
{
    public function testACommandOverTheTimeLimitAnswersAndTheConversationGoesOn(): void
    {
        $start = hrtime(true);
        $long = $this->bash('sleep 70', ['session' => true]);
        $elapsed = (hrtime(true) - $start) / 1E9;

        self::assertTrue($long['timed_out']);
        self::assertTrue($long['session_ended']);
        self::assertLessThan(60, $elapsed, 'Cut at its time limit, not run to the end.');

        $next = $this->bash('echo suite', ['session' => true]);

        self::assertSame("suite\n", $next['stdout'], $next['stderr']);
        self::assertSame('started', $next['session']);
    }
}
