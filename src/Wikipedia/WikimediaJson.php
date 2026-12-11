<?php

declare(strict_types=1);

namespace App\Wikipedia;

/**
 * Reads the JSON of Wikipedia's and Wikidata's APIs without trusting its shape: a missing key or another type is null,
 * never an error. Shared by WikipediaArticles and App\Image\WikipediaImages.
 */
final class WikimediaJson
{
    /** What the API's JSON holds at a path, null when it holds nothing there. */
    public static function at(mixed $data, string|int ...$path): mixed
    {
        foreach ($path as $key) {
            if (!\is_array($data) || !\array_key_exists($key, $data)) {
                return null;
            }
            $data = $data[$key];
        }

        return $data;
    }

    /** A string the API's JSON holds at a path, null when it holds another type there. */
    public static function text(mixed $data, string|int ...$path): ?string
    {
        $value = self::at($data, ...$path);

        return \is_string($value) ? $value : null;
    }
}
