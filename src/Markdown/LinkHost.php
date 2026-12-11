<?php

declare(strict_types=1);

namespace App\Markdown;

use League\CommonMark\Node\Inline\AbstractInline;

/**
 * The host an external link leads to, shown in plain text right after it (ExternalLinksExtension).
 */
final class LinkHost extends AbstractInline
{
    public function __construct(
        public readonly string $host,
    ) {
        parent::__construct();
    }
}
