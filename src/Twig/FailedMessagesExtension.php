<?php

declare(strict_types=1);

namespace App\Twig;

use App\Messenger\FailedMessages;
use Twig\Attribute\AsTwigFunction;

/**
 * How many messages the worker could not handle: the badge of "Failures" in the administration's menu (on admin pages
 * only, one COUNT each).
 */
final readonly class FailedMessagesExtension
{
    public function __construct(
        private FailedMessages $failures,
    ) {
    }

    #[AsTwigFunction('failed_message_count')]
    public function count(): int
    {
        return $this->failures->count();
    }
}
