<?php

declare(strict_types=1);

namespace App\Chat;

/**
 * A turn is still running in the worker: deleting now would leave an orphaned history.
 */
final class ConversationBusyException extends \RuntimeException
{
}
