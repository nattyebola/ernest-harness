<?php

declare(strict_types=1);

namespace App\Wikipedia;

/**
 * An article a subject leads to (WikipediaArticles::find()): its wiki's language, its exact title, the name of its lead
 * image and its Wikidata item, when it has them.
 */
final readonly class WikipediaArticle
{
    public function __construct(
        public string $language,
        public string $title,
        public ?string $lead,
        public ?string $item,
    ) {
    }
}
