<?php

declare(strict_types=1);

namespace App\Tests;

use Symfony\Component\Finder\Finder;
use Symfony\Component\Translation\Loader\XliffFileLoader;
use Symfony\Component\Translation\Translator;

/**
 * Real translator loaded with the project's files: unit tests check the real texts.
 */
final class TestTranslator
{
    public static function create(string $locale = 'fr'): Translator
    {
        $translator = new Translator($locale);
        $translator->setFallbackLocales(['en']);
        $translator->addLoader('xlf', new XliffFileLoader());
        foreach (new Finder()->files()->in(__DIR__.'/../translations')->depth(0)->name('*.xlf') as $file) {
            // "prompts+intl-icu.fr.xlf" → domain "prompts+intl-icu", locale "fr"
            [$domain, $fileLocale] = explode('.', $file->getBasename('.xlf'), 2);
            $translator->addResource('xlf', $file->getPathname(), $fileLocale, $domain);
        }

        return $translator;
    }
}
