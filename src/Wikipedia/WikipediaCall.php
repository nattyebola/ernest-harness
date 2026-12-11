<?php

declare(strict_types=1);

namespace App\Wikipedia;

/**
 * What RunCommand does with a `wikipedia` command once the article is in scratch/: print the overview (the call alone),
 * or send the command to the jail with its start replaced by a `cat` of the file.
 */
final readonly class WikipediaCall
{
    private function __construct(
        public ?string $output,
        public ?string $command,
    ) {
    }

    public static function output(string $output): self
    {
        return new self($output, null);
    }

    public static function command(string $command): self
    {
        return new self(null, $command);
    }
}
