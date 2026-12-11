<?php

declare(strict_types=1);

namespace App\Eval;

use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Contracts\Service\ServiceProviderInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

use function Symfony\Component\String\u;

/**
 * The evals' vocabulary in one language: each EvalStep's phrases are the translation of "step.<key>" in the "evals"
 * domain, several variants separated by "|". "{name}" marks an argument; everything else must match exactly
 * (case-insensitive, extra spaces ignored).
 */
final readonly class Phrases
{
    public const string DOMAIN = 'evals';

    /**
     * @param ServiceProviderInterface<EvalStep> $steps
     */
    public function __construct(
        #[AutowireLocator(EvalStep::TAG)]
        private ServiceProviderInterface $steps,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * The step a phrase of a file means, and its arguments; null when no phrase of the vocabulary matches.
     *
     * @return array{string, array<string, string>}|null
     */
    public function match(string $language, string $text): ?array
    {
        // A typographic apostrophe (’) is typed as often as the straight one.
        $text = u($text)->collapseWhitespace()->replace('’', "'")->toString();
        foreach (array_keys($this->steps->getProvidedServices()) as $key) {
            foreach ($this->variants($key, $language) as $variant) {
                if (1 === preg_match($this->pattern($variant), $text, $match)) {
                    return [$key, array_filter($match, is_string(...), \ARRAY_FILTER_USE_KEY)];
                }
            }
        }

        return null;
    }

    /**
     * Every phrase of the vocabulary in a language, for the error message of an unknown one.
     *
     * @return list<string>
     */
    public function all(string $language): array
    {
        $all = [];
        foreach (array_keys($this->steps->getProvidedServices()) as $key) {
            array_push($all, ...$this->variants($key, $language));
        }
        sort($all);

        return $all;
    }

    /**
     * A word of the files' own syntax (the runs tag), in a language.
     */
    public function word(string $key, string $language): string
    {
        return $this->translator->trans($key, domain: self::DOMAIN, locale: $language);
    }

    public function step(string $key): EvalStep
    {
        return $this->steps->get($key);
    }

    /**
     * @return list<string>
     */
    private function variants(string $key, string $language): array
    {
        return array_values(array_filter(array_map(trim(...), explode('|', $this->translator->trans('step.'.$key, domain: self::DOMAIN, locale: $language)))));
    }

    private function pattern(string $variant): string
    {
        $quoted = preg_quote(preg_replace('/\s+/u', ' ', $variant) ?? $variant, '/');

        // "\{name\}" (escaped by preg_quote) becomes a named group; an argument never spans a quote.
        return '/^'.preg_replace('/\\\\\{(\w+)\\\\\}/', '(?P<$1>[^"]+?)', $quoted).'$/iu';
    }
}
