<?php

declare(strict_types=1);

namespace App\OpenRouter;

/**
 * Flattens the parts of OpenRouter's OpenAPI spec that Ernest relies on into one line per field, so that two versions
 * of the spec compare with a plain diff (app:openrouter:contract, reference in config/openrouter/contract.txt).
 *
 * Each line: "<METHOD> <path> <where> <field path>: <type> [flags]", sorted. Descriptions and examples are dropped (they
 * change all the time and break nothing); enums are kept when short (a value Ernest sends could disappear).
 */
final class OpenApiContract
{
    /**
     * The operations Ernest calls, directly or through symfony/ai's OpenRouter bridge (table in docs/connectors.md,
     * "Checking OpenRouter's API"). A new one: add it here and there, then regenerate the reference.
     */
    public const array OPERATIONS = [
        ['get', '/models'],
        ['get', '/models/{author}/{slug}/endpoints'],
        ['get', '/credits'],
        ['get', '/key'],
        ['get', '/generation'],
        ['get', '/audio/speech/models'],
        ['get', '/audio/transcriptions/models'],
        ['post', '/audio/speech'],
        ['post', '/audio/transcriptions'],
        ['post', '/chat/completions'],
    ];

    /** Responses read: success and the rate limit refusal (OpenRouterRateLimitedClient, RateLimitNotice). */
    private const array STATUSES = ['200', '429'];
    private const int MAX_DEPTH = 10;
    private const int MAX_ENUM = 15;

    /** @var list<string> */
    private array $lines = [];

    /**
     * @param array<array-key, mixed> $spec the decoded OpenAPI document
     */
    private function __construct(private readonly array $spec)
    {
    }

    /**
     * @param array<array-key, mixed> $spec the decoded OpenAPI document
     *
     * @return list<string> one line per field, sorted, each once
     */
    public static function of(array $spec): array
    {
        $contract = new self($spec);
        foreach (self::OPERATIONS as [$method, $route]) {
            $contract->operation($method, $route);
        }
        // The same line twice (a field reached by two branches) once only.
        $lines = array_values(array_unique($contract->lines));
        sort($lines, \SORT_STRING);

        return $lines;
    }

    private function operation(string $method, string $route): void
    {
        $prefix = strtoupper($method).' '.$route;
        $item = $this->map($this->map($this->spec['paths'] ?? null)[$route] ?? null);
        if (!isset($item[$method])) {
            $this->lines[] = $prefix.': <missing from the spec>';

            return;
        }
        $operation = $this->map($item[$method]);
        if (self::truthy($operation['deprecated'] ?? null)) {
            $this->lines[] = $prefix.': <deprecated>';
        }
        // Parameters of the path, then of the operation, which overrides one of the same name and place.
        $parameters = [];
        foreach ([...$this->list($item['parameters'] ?? null), ...$this->list($operation['parameters'] ?? null)] as $parameter) {
            $parameter = $this->map($this->resolve($parameter)[0]);
            $parameters[$this->text($parameter['in'] ?? null).' '.$this->text($parameter['name'] ?? null)] = $parameter;
        }
        foreach ($parameters as $parameter) {
            $schema = $this->map($this->resolve($parameter['schema'] ?? [])[0]);
            $schema['deprecated'] = $parameter['deprecated'] ?? null;
            $this->emit($prefix.' '.$this->text($parameter['in'] ?? null), $this->text($parameter['name'] ?? null), $schema, self::truthy($parameter['required'] ?? false));
        }
        $body = $this->map($this->resolve($operation['requestBody'] ?? [])[0]);
        foreach ($this->sorted($this->map($body['content'] ?? null)) as $media => $content) {
            $this->walk($prefix.' request '.$media, '', $this->map($content)['schema'] ?? [], true);
        }
        foreach (self::STATUSES as $status) {
            $response = $this->map($this->resolve($this->map($operation['responses'] ?? null)[$status] ?? [])[0]);
            foreach ($this->sorted($this->map($response['headers'] ?? null)) as $header => $definition) {
                $definition = $this->map($this->resolve($definition)[0]);
                $this->emit($prefix.' '.$status.' header', strtolower((string) $header), $this->map($this->resolve($definition['schema'] ?? [])[0]), false);
            }
            foreach ($this->sorted($this->map($response['content'] ?? null)) as $media => $content) {
                $this->walk($prefix.' '.$status.' '.$media, '', $this->map($content)['schema'] ?? [], true);
            }
        }
    }

    /**
     * @param list<string> $stack the components followed to get here, to stop on a recursive one
     */
    private function walk(string $prefix, string $path, mixed $schema, bool $required = false, array $stack = [], int $depth = 0): void
    {
        [$schema, $name] = $this->resolve($schema);
        if (!$this->isSchema($schema)) {
            return;
        }
        if (null !== $name && \in_array($name, $stack, true)) {
            $this->lines[] = \sprintf('%s %s: <recursive %s>', $prefix, $path, $name);

            return;
        }
        if (null !== $name) {
            $stack[] = $name;
        }
        if ($depth > self::MAX_DEPTH) {
            $this->lines[] = \sprintf('%s %s: <deeper>', $prefix, $path);

            return;
        }

        if (\array_key_exists('allOf', $schema)) {
            $schema = $this->mergeAllOf($schema);
        }

        $emitted = false;
        foreach (['oneOf', 'anyOf'] as $key) {
            if (!\array_key_exists($key, $schema)) {
                continue;
            }
            $originals = $this->list($schema[$key]);
            $branches = array_map(fn (mixed $original): array => [$this->map($this->resolve($original)[0]), $this->resolve($original)[1]], $originals);
            $simple = array_all($branches, static fn (array $branch): bool => !self::truthy($branch[0]['properties'] ?? null)
                && !self::truthy($branch[0]['items'] ?? null)
                && !\array_key_exists('oneOf', $branch[0]) && !\array_key_exists('anyOf', $branch[0]) && !\array_key_exists('allOf', $branch[0]));
            if ($simple) {
                // A union of plain types ("string|null"): one line.
                $types = [];
                foreach ($branches as [$branch]) {
                    array_push($types, ...explode('|', $this->typeOf($branch) ?? 'any'));
                }
                $types = array_values(array_unique($types));
                sort($types, \SORT_STRING);
                $this->emit($prefix, $path, ['type' => null] + $schema, $required, implode('|', $types));

                return;
            }
            $this->emit($prefix, $path, ['type' => null] + $schema, $required, $key);
            foreach ($branches as $i => [$branch, $branchName]) {
                $title = $branch['title'] ?? null;
                $label = $branchName ?? (\is_string($title) && '' !== $title ? $title : '#'.$i);
                if ('null' === ($branch['type'] ?? null)) {
                    $this->lines[] = \sprintf('%s %s<%s>: null', $prefix, $path, $key);
                    continue;
                }
                $this->walk($prefix, \sprintf('%s<%s>', $path, $label), $originals[$i], false, $stack, $depth + 1);
            }
            if (!self::truthy($schema['properties'] ?? null)) {
                return;
            }
            // Properties beside the branches (an allOf part's oneOf): walked too.
            $emitted = true;
            break;
        }

        if (!$emitted) {
            $this->emit($prefix, $path, $schema, $required);
        }
        $requiredFields = $this->list($schema['required'] ?? null);
        foreach ($this->sorted($this->map($schema['properties'] ?? null)) as $property => $sub) {
            $this->walk($prefix, $path.'.'.$property, $sub, \in_array((string) $property, $requiredFields, true), $stack, $depth + 1);
        }
        $additional = $schema['additionalProperties'] ?? null;
        if (\is_array($additional) && [] !== $additional && !array_is_list($additional)) {
            $this->walk($prefix, $path.'.*', $additional, false, $stack, $depth + 1);
        }
        if (\array_key_exists('items', $schema)) {
            $this->walk($prefix, $path.'[]', $schema['items'], false, $stack, $depth + 1);
        }
    }

    /**
     * @param array<array-key, mixed> $schema
     */
    private function emit(string $prefix, string $path, array $schema, bool $required, string $extra = ''): void
    {
        $flags = [];
        if ($required) {
            $flags[] = 'required';
        }
        if (self::truthy($schema['deprecated'] ?? null)) {
            $flags[] = 'deprecated';
        }
        if (\array_key_exists('enum', $schema)) {
            $values = $this->list($schema['enum']);
            if (\count($values) <= self::MAX_ENUM) {
                $encoded = array_map($this->json(...), $values);
                sort($encoded, \SORT_STRING);
                $flags[] = 'enum('.implode(',', $encoded).')';
            } else {
                $flags[] = \sprintf('enum(more than %d values)', self::MAX_ENUM);
            }
        }
        $type = $this->typeOf($schema) ?? ('' !== $extra ? $extra : 'any');
        $this->lines[] = \sprintf('%s %s: %s%s', $prefix, '' !== $path ? $path : '.', $type, [] !== $flags ? ' ['.implode(' ', $flags).']' : '');
    }

    /**
     * @param array<array-key, mixed> $schema
     */
    private function typeOf(array $schema): ?string
    {
        if (\array_key_exists('const', $schema)) {
            return 'const '.$this->json($schema['const']);
        }
        $type = $schema['type'] ?? null;
        $types = \is_array($type) ? array_map($this->text(...), $type) : (self::truthy($type) ? [$this->text($type)] : []);
        if (self::truthy($schema['nullable'] ?? null)) {
            $types[] = 'null';
        }
        $types = array_values(array_unique($types));
        sort($types, \SORT_STRING);

        return [] !== $types ? implode('|', $types) : null;
    }

    /**
     * allOf: one object made of all its parts, a part's own allOf included; a part's oneOf or anyOf is kept (the first
     * one), so that a change there still shows.
     *
     * @param array<array-key, mixed> $schema
     *
     * @return array<array-key, mixed>
     */
    private function mergeAllOf(array $schema, int $depth = 0): array
    {
        $merged = $schema;
        unset($merged['allOf']);
        $properties = $this->map($merged['properties'] ?? null);
        $requiredFields = $this->list($merged['required'] ?? null);
        foreach ($this->list($schema['allOf'] ?? null) as $part) {
            $part = $this->map($this->resolve($part)[0]);
            if (\array_key_exists('allOf', $part) && $depth < self::MAX_DEPTH) {
                $part = $this->mergeAllOf($part, $depth + 1);
            }
            $properties = array_replace($properties, $this->map($part['properties'] ?? null));
            $requiredFields = [...$requiredFields, ...$this->list($part['required'] ?? null)];
            foreach (['type', 'additionalProperties', 'items', 'oneOf', 'anyOf'] as $key) {
                if (\array_key_exists($key, $part) && !\array_key_exists($key, $merged)) {
                    $merged[$key] = $part[$key];
                }
            }
        }
        $merged['properties'] = $properties;
        $merged['required'] = $requiredFields;
        $merged['type'] ??= 'object';

        return $merged;
    }

    /**
     * Follows $ref; a reference leading back to itself stops there.
     *
     * @return array{0: mixed, 1: string|null} the schema, and the name of the last component followed
     */
    private function resolve(mixed $schema): array
    {
        $name = null;
        $followed = [];
        while (\is_array($schema) && \is_string($schema['$ref'] ?? null) && !isset($followed[$schema['$ref']])) {
            $reference = $schema['$ref'];
            $followed[$reference] = true;
            $slash = strrpos($reference, '/');
            $name = false === $slash ? $reference : substr($reference, $slash + 1);
            $node = $this->spec;
            foreach (explode('/', ltrim($reference, '#/')) as $part) {
                $node = \is_array($node) ? $node[$part] ?? null : null;
            }
            $schema = $node;
        }

        return [$schema, $name];
    }

    /**
     * A JSON object: an empty one decodes as an empty array, a non-empty list is not one.
     *
     * @phpstan-assert-if-true array<array-key, mixed> $value
     */
    private function isSchema(mixed $value): bool
    {
        return \is_array($value) && ([] === $value || !array_is_list($value));
    }

    /**
     * @return array<array-key, mixed>
     */
    private function map(mixed $value): array
    {
        return $this->isSchema($value) ? $value : [];
    }

    /**
     * @return list<mixed>
     */
    private function list(mixed $value): array
    {
        return \is_array($value) ? array_values($value) : [];
    }

    /**
     * Keys in the order of the reference (byte order, which is code point order for UTF-8).
     *
     * @param array<array-key, mixed> $map
     *
     * @return array<array-key, mixed>
     */
    private function sorted(array $map): array
    {
        ksort($map, \SORT_STRING);

        return $map;
    }

    /** JSON as the reference writes it: Unicode escaped, slashes not. */
    private function json(mixed $value): string
    {
        return json_encode($value, \JSON_UNESCAPED_SLASHES | \JSON_PRESERVE_ZERO_FRACTION | \JSON_THROW_ON_ERROR);
    }

    private function text(mixed $value): string
    {
        return \is_scalar($value) ? (string) $value : '';
    }

    /** As Python's truth test, which the reference was first written with: null, false, 0, "" and [] are false. */
    private static function truthy(mixed $value): bool
    {
        return null !== $value && false !== $value && 0 !== $value && 0.0 !== $value && '' !== $value && [] !== $value;
    }
}
