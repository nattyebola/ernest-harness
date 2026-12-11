<?php

declare(strict_types=1);

namespace App\Twig;

use App\Chat\TranscriptEntry;
use App\Voice\SpokenText;
use Twig\Attribute\AsTwigFunction;

/**
 * How many chunks a bubble's 🔊 reads (chat/_listen.html.twig): the speech controller fetches them one after the
 * other, the next one while the current one plays.
 */
final readonly class SpeechExtension
{
    public function __construct(
        private SpokenText $spoken,
    ) {
    }

    #[AsTwigFunction('spoken_chunks')]
    public function chunks(TranscriptEntry $bubble): int
    {
        return \count($this->spoken->chunks($bubble->spokenMarkdown()));
    }
}
