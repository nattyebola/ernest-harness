<?php

declare(strict_types=1);

namespace App\Tests\OpenRouter;

use App\OpenRouter\OpenApiContract;
use PHPUnit\Framework\TestCase;

/**
 * The flattening the reference config/openrouter/contract.txt is written with: a change here changes every line of it.
 */
final class OpenApiContractTest extends TestCase
{
    public function testFieldsOfTheOperationsErnestCallsBecomeOneSortedLineEach(): void
    {
        $lines = OpenApiContract::of($this->spec());

        // Only the operations Ernest calls; one missing from the spec says so.
        self::assertNotContains('GET /unrelated', array_map(static fn (string $line): string => substr($line, 0, 14), $lines));
        self::assertContains('GET /credits: <missing from the spec>', $lines);
        self::assertContains('GET /key: <deprecated>', $lines);
        self::assertSame($lines, array_values(array_unique($lines)), 'Each line once.');
        $sorted = $lines;
        sort($sorted, \SORT_STRING);
        self::assertSame($sorted, $lines, 'Sorted: two contracts compare with a plain diff.');
    }

    public function testTypesFlagsAndReferencesAreKeptDescriptionsDropped(): void
    {
        $lines = OpenApiContract::of($this->spec());

        self::assertContains('GET /models query output_modalities: string [enum("speech","text")]', $lines);
        self::assertContains('GET /models 200 application/json .: object [required]', $lines);
        // $ref followed, required kept, a nullable type, a deprecated field.
        self::assertContains('GET /models 200 application/json .data[].id: string [required]', $lines);
        self::assertContains('GET /models 200 application/json .data[].expiration_date: null|string', $lines);
        self::assertContains('GET /models 200 application/json .data[].old: integer [deprecated]', $lines);
        // A union of plain types is one line; a long enum is not listed.
        self::assertContains('GET /models 200 application/json .data[].context: integer|null', $lines);
        self::assertContains('GET /models 200 application/json .data[].modality: string [enum(more than 15 values)]', $lines);
        self::assertContains('GET /models 429 header x-ratelimit-reset: string', $lines);
        self::assertContains('GET /models query category: string', $lines, 'A parameter of the path.');
        self::assertEmpty(array_filter($lines, static fn (string $line): bool => str_contains($line, 'A model')), 'No description.');
    }

    public function testCompositionsAndRecursionAreFlattened(): void
    {
        $lines = OpenApiContract::of($this->spec());

        // allOf: one object of all its parts.
        self::assertContains('POST /chat/completions request application/json .: oneOf [required]', $lines, 'A part\'s oneOf, beside the properties.');
        self::assertContains('POST /chat/completions request application/json .model: string [required]', $lines);
        self::assertContains('POST /chat/completions request application/json .stream: boolean', $lines);
        // oneOf of objects: one line per branch, named after its component.
        self::assertContains('POST /chat/completions request application/json .messages[]: oneOf', $lines);
        self::assertContains('POST /chat/completions request application/json .messages[]<UserMessage>.role: const "user" [required]', $lines);
        self::assertContains('POST /chat/completions request application/json .messages[]<#1>.text: string', $lines);
        // A part's own allOf and oneOf are kept.
        self::assertContains('POST /chat/completions request application/json .provider: string', $lines);
        self::assertContains('POST /chat/completions request application/json <#0>.prompt: string [required]', $lines);
        // A component that contains itself stops there.
        self::assertContains('POST /chat/completions request application/json .tree.children[]: <recursive Tree>', $lines);
    }

    /**
     * @return array<string, mixed>
     */
    private function spec(): array
    {
        $model = [
            'type' => 'object',
            'description' => 'A model',
            'required' => ['id'],
            'properties' => [
                'id' => ['type' => 'string'],
                'expiration_date' => ['type' => 'string', 'nullable' => true],
                'old' => ['type' => 'integer', 'deprecated' => true],
                'context' => ['anyOf' => [['type' => 'integer'], ['type' => 'null']]],
                'modality' => ['type' => 'string', 'enum' => array_map(static fn (int $i): string => 'm'.$i, range(1, 16))],
            ],
        ];

        return [
            'paths' => [
                '/unrelated' => ['get' => ['responses' => []]],
                '/key' => ['get' => ['deprecated' => true, 'responses' => []]],
                '/models' => ['parameters' => [['in' => 'query', 'name' => 'category', 'schema' => ['type' => 'string']]], 'get' => [
                    'parameters' => [['in' => 'query', 'name' => 'output_modalities', 'schema' => ['type' => 'string', 'enum' => ['text', 'speech']]]],
                    'responses' => [
                        '200' => ['content' => ['application/json' => ['schema' => [
                            'type' => 'object',
                            'properties' => ['data' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Model']]],
                        ]]]],
                        '429' => ['headers' => ['X-RateLimit-Reset' => ['schema' => ['type' => 'string']]]],
                    ],
                ]],
                '/chat/completions' => ['post' => [
                    'requestBody' => ['content' => ['application/json' => ['schema' => ['allOf' => [
                        ['type' => 'object', 'required' => ['model'], 'properties' => ['model' => ['type' => 'string']]],
                        ['properties' => [
                            'stream' => ['type' => 'boolean'],
                            'messages' => ['type' => 'array', 'items' => ['oneOf' => [
                                ['$ref' => '#/components/schemas/UserMessage'],
                                ['type' => 'object', 'properties' => ['text' => ['type' => 'string']]],
                            ]]],
                            'tree' => ['$ref' => '#/components/schemas/Tree'],
                            'loop' => ['$ref' => '#/components/schemas/Loop'],
                        ]],
                        ['allOf' => [['properties' => ['provider' => ['type' => 'string']]]], 'oneOf' => [
                            ['type' => 'object', 'required' => ['prompt'], 'properties' => ['prompt' => ['type' => 'string']]],
                            ['type' => 'object', 'required' => ['messages']],
                        ]],
                    ]]]]],
                    'responses' => [],
                ]],
            ],
            'components' => ['schemas' => [
                'Model' => $model,
                'UserMessage' => ['type' => 'object', 'required' => ['role'], 'properties' => ['role' => ['const' => 'user']]],
                'Loop' => ['$ref' => '#/components/schemas/Loop'],
                'Tree' => ['type' => 'object', 'properties' => ['children' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Tree']]]],
            ]],
        ];
    }
}
