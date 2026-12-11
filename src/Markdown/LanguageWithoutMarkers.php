<?php

declare(strict_types=1);

namespace App\Markdown;

use Tempest\Highlight\Injection;
use Tempest\Highlight\Language;
use Tempest\Highlight\Languages\Base\Injections\AdditionInjection;
use Tempest\Highlight\Languages\Base\Injections\BlurInjection;
use Tempest\Highlight\Languages\Base\Injections\CustomClassInjection;
use Tempest\Highlight\Languages\Base\Injections\DeletionInjection;
use Tempest\Highlight\Languages\Base\Injections\EmphasizeInjection;
use Tempest\Highlight\Languages\Base\Injections\StrongInjection;
use Tempest\Highlight\Languages\Base\Patterns\AdditionEndTokenPattern;
use Tempest\Highlight\Languages\Base\Patterns\AdditionStartTokenPattern;
use Tempest\Highlight\Languages\Base\Patterns\DeletionEndTokenPattern;
use Tempest\Highlight\Languages\Base\Patterns\DeletionStartTokenPattern;
use Tempest\Highlight\Pattern;

/**
 * A tempest/highlight language without the markers every language inherits from BaseLanguage.
 *
 * Those markers let the author of the code dress it up: `{:class:text:}` puts any class on the text (the site's
 * own classes included: `modal-backdrop` blacks the page out), `{_ _}`, `{~ ~}`, `{* *}` hide their delimiters,
 * `{+ +}` and `{- -}` replace theirs with addition/deletion spans. Here the author is the model, steerable by any
 * file it reads, so they are dropped with the patterns that only protect their delimiters: the code is shown
 * exactly as written. The language's own injections stay: they highlight real syntax (CSS and JS inside HTML,
 * PHP doc comments, heredocs and attributes, Blade and Twig tags…) without changing the text.
 */
final readonly class LanguageWithoutMarkers implements Language
{
    private const array MARKERS = [
        BlurInjection::class,
        EmphasizeInjection::class,
        StrongInjection::class,
        CustomClassInjection::class,
        AdditionInjection::class,
        DeletionInjection::class,
        AdditionStartTokenPattern::class,
        AdditionEndTokenPattern::class,
        DeletionStartTokenPattern::class,
        DeletionEndTokenPattern::class,
    ];

    public function __construct(private Language $language)
    {
    }

    public function getName(): string
    {
        return $this->language->getName();
    }

    /**
     * @return array<mixed> untyped in tempest's Language
     */
    public function getAliases(): array
    {
        return $this->language->getAliases();
    }

    /**
     * @return list<Injection>
     */
    public function getInjections(): array
    {
        return array_values(array_filter($this->language->getInjections(), $this->isNotAMarker(...)));
    }

    /**
     * @return list<Pattern>
     */
    public function getPatterns(): array
    {
        return array_values(array_filter($this->language->getPatterns(), $this->isNotAMarker(...)));
    }

    private function isNotAMarker(Injection|Pattern $injectionOrPattern): bool
    {
        return !\in_array($injectionOrPattern::class, self::MARKERS, true);
    }
}
