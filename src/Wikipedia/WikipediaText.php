<?php

declare(strict_types=1);

namespace App\Wikipedia;

/**
 * An article's text as Wikipedia's TextExtracts gives it: no markup, sections as "== Title ==" lines (deeper ones with
 * more "="), and the article's address.
 */
final readonly class WikipediaText
{
    public function __construct(
        public WikipediaArticle $article,
        public string $url,
        public string $text,
    ) {
    }
}
