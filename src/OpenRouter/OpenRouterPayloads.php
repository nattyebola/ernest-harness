<?php

declare(strict_types=1);

namespace App\OpenRouter;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Checks what OpenRouter sends against what the harness reads from it, when it arrives: a field renamed, removed or
 * of another type is said on the "openrouter" log channel instead of being read as a default (0 $, no tools, an
 * empty list). Never throws and never changes the payload: the callers go on as before.
 *
 * Each reader declares the shape it relies on (a Validator Collection, allowing extra fields: a new field is never a
 * problem); one warning per field and per check, however many entries share the problem. The documented side of the
 * contract (OpenRouter's OpenAPI spec) is watched by `bin/console app:openrouter:contract`.
 */
final readonly class OpenRouterPayloads
{
    public function __construct(
        private ValidatorInterface $validator,
        #[Target('openrouter')]
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param string $source the request, as "GET /models"
     */
    public function check(string $source, mixed $payload, Constraint $shape): void
    {
        $this->checkEach($source, [$payload], $shape);
    }

    /**
     * @param string       $source  the request, as "GET /models"
     * @param array<mixed> $entries the entries of one answer (or of several answers to the same request)
     */
    public function checkEach(string $source, array $entries, Constraint $shape): void
    {
        /** @var array<string, array{problem: string, count: int, example: string}> $problems by field */
        $problems = [];
        foreach ($entries as $index => $entry) {
            foreach ($this->validator->validate($entry, $shape) as $violation) {
                $field = '' === $violation->getPropertyPath() ? '(the payload)' : $violation->getPropertyPath();
                // The template, not the message: the Validator translates messages into the current locale.
                $problems[$field] ??= ['problem' => strtr($violation->getMessageTemplate(), $violation->getParameters()), 'count' => 0, 'example' => $this->nameOf($entry, $index)];
                ++$problems[$field]['count'];
            }
        }

        foreach ($problems as $field => $problem) {
            $this->logger->warning('OpenRouter {source}: {field} {problem} ({count} of {total}, e.g. {example}). Its API may have changed: run bin/console app:openrouter:contract.', [
                'source' => $source,
                'field' => $field,
                'problem' => lcfirst(rtrim($problem['problem'], '.')),
                'count' => $problem['count'],
                'total' => \count($entries),
                'example' => $problem['example'],
            ]);
        }
    }

    /**
     * Something the shapes cannot say (a missing header, a 429 without its limit).
     *
     * @param array<string, mixed> $context
     */
    public function unexpected(string $source, string $what, array $context = []): void
    {
        $this->logger->warning('OpenRouter {source}: '.$what.' Its API may have changed: run bin/console app:openrouter:contract.', ['source' => $source] + $context);
    }

    private function nameOf(mixed $entry, int|string $index): string
    {
        foreach (['id', 'tag', 'provider_slug'] as $key) {
            if (\is_array($entry) && \is_string($entry[$key] ?? null)) {
                return $entry[$key];
            }
        }

        return '#'.$index;
    }
}
