<?php

declare(strict_types=1);

namespace App\Tests\Sandbox\Server;

use App\Sandbox\Jail;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Uid\Uuid;

/**
 * At most Jail::MAX_SESSIONS live sessions (debt X2): a new one stops the least recently used idle session, whose
 * next command starts a fresh shell. Runs alone (EXCLUSIVE): it fills the sandbox, other tests' sessions would go.
 */
#[Group('sandbox')]
final class SessionCapTest extends SandboxTestCase
{
    protected const bool EXCLUSIVE = true;

    /** @var list<string> */
    private array $conversations = [];

    protected function tearDown(): void
    {
        foreach ($this->conversations as $conversation) {
            $this->stop($conversation);
        }
        parent::tearDown();
    }

    public function testANewSessionStopsTheLeastRecentlyUsedOne(): void
    {
        for ($i = 0; $i <= Jail::MAX_SESSIONS; ++$i) {
            $this->conversations[] = Uuid::v4()->toRfc4122();
            $started = $this->bash('X='.$i, ['session' => true, 'conversation' => $this->conversations[$i]]);
            self::assertSame('started', $started['session'], (string) $i);
        }

        $last = $this->bash('echo "x=$X"', ['session' => true, 'conversation' => $this->conversations[Jail::MAX_SESSIONS]]);
        $first = $this->bash('echo "x=$X"', ['session' => true, 'conversation' => $this->conversations[0]]);

        self::assertSame(['continued', 'x='.Jail::MAX_SESSIONS."\n"], [$last['session'], $last['stdout']]);
        // "restarted", not "started": the model counted on its variables and is told they are gone (debt X2).
        self::assertSame(['restarted', "x=\n"], [$first['session'], $first['stdout']], 'The oldest session made room for the last one.');
    }
}
