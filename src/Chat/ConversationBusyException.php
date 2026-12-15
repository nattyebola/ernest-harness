<?php

declare(strict_types=1);

namespace App\Chat;

/**
 * The conversation has a turn: deleting it now would leave an orphaned history (a running turn), and it takes no other
 * message until the turn ends (queued or running).
 */
final class ConversationBusyException extends \RuntimeException
{
}
