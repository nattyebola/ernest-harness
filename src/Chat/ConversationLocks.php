<?php

declare(strict_types=1);

namespace App\Chat;

use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * A conversation's lock: held by the worker during a turn (one turn at a time per conversation, whatever the number of
 * workers), checked by deletion. A single definition of the key so that every caller refers to the same lock.
 *
 * Whether a turn is alive is its heartbeat's business (TurnHeartbeat), not a lock's.
 */
final readonly class ConversationLocks
{
    // The worker refreshes it with the turn's heartbeat (TurnHeartbeat: before each model call and tool, and every 30 s
    // by SIGALRM, model calls that block for minutes included): a dead worker's lock expires when its turn becomes an
    // orphan, and the conversation's next turn can start.
    public const float TTL = TurnHeartbeat::SILENCE;

    public function __construct(private LockFactory $locks)
    {
    }

    public function of(Uuid|string $conversationId): SharedLockInterface
    {
        $id = $conversationId instanceof Uuid ? $conversationId->toRfc4122() : $conversationId;

        return $this->locks->createLock('conversation-'.$id, ttl: self::TTL);
    }
}
