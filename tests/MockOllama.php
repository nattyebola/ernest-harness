<?php

declare(strict_types=1);

namespace App\Tests;

use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Replaces every HTTP response in tests (framework.http_client.mock_response_factory):
 * no test may unload the real model from the machine's GPU.
 */
final class MockOllama
{
    /** @var list<array{method: string, url: string, body: string, max_duration: mixed, timeout: mixed}> */
    public static array $requests = [];

    /** @var list<string> models that /api/ps reports as loaded */
    public static array $loaded = ['qwen3:14b'];

    /** @var array<string, array{size: int, tools: bool}> models on Ollama's disk (/api/tags), changed by pull and delete */
    public static array $stored = [];

    /** @var string|null NDJSON answer of the next /api/pull; null: a short successful download (the model gets stored) */
    public static ?string $pull = null;

    /** Run when /api/pull is asked, before it answers: what the site does while the worker downloads. */
    public static ?\Closure $duringPull = null;

    /** Whether a model downloaded by /api/pull can use tools. */
    public static bool $pulledWithTools = true;

    /** @var array<string, int>|null sizes at Ollama's registry by model ("qwen3:14b"); null: every model weighs 1 GB */
    public static ?array $registry = null;

    /** Ollama is stopped: its API cannot be reached (App\Model\ConnectorBackends sees it down). */
    public static bool $ollamaDown = false;

    /** The registry does not answer (503). */
    public static bool $registryDown = false;

    /** @var array<string, int> VRAM /api/ps reports for the loaded models, by name */
    public static array $loadedVram = [];

    /** Wikipedia's and Wikidata's APIs (photos of ```image blocks); null: every answer empty (nothing found). */
    public static ?Image\FakeWikimedia $wikimedia = null;

    /** @var list<string|iterable<string>> bodies answered to /api/chat, in order (then "{}"); a generator runs when the answer is read */
    public static array $chat = [];

    /** @var list<string> bodies answered to the sandbox's /bash, in order (then "{}") */
    public static array $bash = [];

    /** @var list<array<string, mixed>> OpenRouter catalogue entries answered to /api/v1/models (null: a failure) */
    public static ?array $openRouterModels = self::OPEN_ROUTER_MODELS;

    /**
     * Synthetic OpenRouter catalogue: the default model; a cheaper, newer, unscored model; a model with a video output,
     * the modality the bridge's own catalogue throws on, and no tools.
     */
    public const array OPEN_ROUTER_MODELS = [
        [
            'id' => 'qwen/qwen4-max', 'name' => 'Qwen: Qwen4 Max', 'created' => 1794795526, 'context_length' => 262144,
            'architecture' => ['input_modalities' => ['text'], 'output_modalities' => ['text']],
            'pricing' => ['prompt' => '0.000001425', 'completion' => '0.000004275', 'input_cache_read' => '0.00000007125'],
            'supported_parameters' => ['tools', 'tool_choice', 'structured_outputs', 'temperature'],
            'benchmarks' => ['design_arena' => [], 'artificial_analysis' => ['intelligence_index' => 42.8, 'coding_index' => null]],
        ],
        [
            'id' => 'example/small-coder', 'name' => 'Example: Small Coder', 'created' => 1795000000, 'context_length' => 32768,
            'architecture' => ['input_modalities' => ['text'], 'output_modalities' => ['text']],
            'pricing' => ['prompt' => '0.0000001', 'completion' => '0.0000004'],
            'supported_parameters' => ['tools', 'temperature'],
        ],
        [
            // Batch processing (answers later): never offered to the terminal.
            'id' => 'example/small-coder:batch', 'name' => 'Example: Small Coder (batch)', 'created' => 1795000000, 'context_length' => 32768,
            'architecture' => ['input_modalities' => ['text'], 'output_modalities' => ['text']],
            'pricing' => ['prompt' => '0.00000005', 'completion' => '0.0000002'],
            'supported_parameters' => ['tools', 'temperature'],
        ],
        [
            'id' => 'example/video-maker', 'name' => 'Example: Video Maker', 'created' => 1790000000, 'context_length' => 32768,
            'architecture' => ['input_modalities' => ['text', 'image', 'hologram'], 'output_modalities' => ['text', 'video']],
            'pricing' => ['prompt' => '0.000002', 'completion' => '0.00001'],
            'supported_parameters' => ['temperature'],
        ],
    ];

    /** @var array<string, list<array<string, mixed>>>|null providers answered to /api/v1/models/{id}/endpoints (null: a failure) */
    public static ?array $openRouterEndpoints = self::OPEN_ROUTER_ENDPOINTS;

    /**
     * Synthetic providers of qwen/qwen4-max: the dearer one first, without tools; the cheaper one with tools, the only
     * one the admin page "OpenRouter" averages a turn over. Example: Small Coder at one provider kept by its filters.
     */
    public const array OPEN_ROUTER_ENDPOINTS = [
        'qwen/qwen4-max' => [
            [
                'provider_name' => 'Example Cloud', 'tag' => 'example-cloud', 'quantization' => 'fp8', 'context_length' => 131072,
                'pricing' => ['prompt' => '0.000002', 'completion' => '0.000006', 'discount' => 0],
                'uptime_last_1d' => 99.5, 'latency_last_30m' => ['p50' => 812.4, 'p90' => 1500], 'throughput_last_30m' => ['p50' => 41.6, 'p90' => 60],
                'supported_parameters' => ['temperature'],
            ],
            [
                'provider_name' => 'Alibaba', 'tag' => 'alibaba', 'quantization' => 'unknown', 'context_length' => 262144,
                'pricing' => ['prompt' => '0.000001425', 'completion' => '0.000004275', 'input_cache_read' => '0.00000007125', 'discount' => 0.05],
                'uptime_last_1d' => 100, 'latency_last_30m' => ['p50' => 900, 'p90' => 2000], 'throughput_last_30m' => ['p50' => 60, 'p90' => 80],
                'supported_parameters' => ['tools', 'temperature'],
            ],
        ],
        // Voxtral TTS: each provider its own price per character (here dearer than the model's).
        'mistralai/voxtral-mini-tts-3-0' => [
            // "mistral/eu" missing, as seen at OpenRouter: its voice list names it, its price list does not.
            ['provider_name' => 'Mistral', 'tag' => 'mistral/zdr', 'pricing' => ['prompt' => '0.000016', 'completion' => '0', 'discount' => 0]],
        ],
        'example/small-coder' => [
            [
                'provider_name' => 'Example Cloud', 'tag' => 'example-cloud', 'quantization' => 'bf16', 'context_length' => 16000,
                'pricing' => ['prompt' => '0.0000001', 'completion' => '0.0000004'],
                'uptime_last_1d' => 99.5, 'latency_last_30m' => ['p50' => 500], 'throughput_last_30m' => ['p50' => 100],
                'supported_parameters' => ['tools'],
            ],
        ],
    ];

    /** @var array<string, list<array<string, mixed>>>|null speech and transcription models (/api/v1/audio/{speech,transcriptions}/models) by kind; null: a failure */
    public static ?array $openRouterVoiceModels = self::OPEN_ROUTER_VOICE_MODELS;

    /**
     * Synthetic voice catalogue: the default speech model at two providers (voices listed), a speech model whose provider
     * publishes no voice list, and the default transcription model.
     */
    public const array OPEN_ROUTER_VOICE_MODELS = [
        'speech' => [
            [
                'id' => 'mistralai/voxtral-mini-tts-3-0', 'name' => 'Mistral: Voxtral TTS 3', 'pricing' => ['prompt' => '0.000013', 'completion' => '0'],
                'endpoints' => [
                    ['provider_name' => 'Mistral', 'provider_slug' => 'mistral/eu', 'output_modalities' => [['type' => 'speech', 'supported_parameters' => ['voice' => ['type' => 'enum', 'values' => ['fr_marie_neutral', 'fr_marie_happy']]]]]],
                    ['provider_name' => 'Mistral', 'provider_slug' => 'mistral/zdr', 'output_modalities' => [['type' => 'speech', 'supported_parameters' => ['voice' => ['type' => 'enum', 'values' => ['fr_marie_neutral']]]]]],
                ],
            ],
            [
                // Priced per token, like Gemini's speech: no price per minute.
                'id' => 'example/free-voice', 'name' => 'Example: Free Voice', 'pricing' => ['prompt' => '0.0000005', 'completion' => '0.000009'],
                'endpoints' => [['provider_name' => 'Example Cloud', 'provider_slug' => 'example-cloud', 'output_modalities' => [['type' => 'speech', 'supported_parameters' => ['voice' => ['type' => 'unknown']]]]]],
            ],
        ],
        'transcriptions' => [
            [
                'id' => 'mistralai/voxtral-mini-transcribe-3-0', 'name' => 'Mistral: Voxtral Mini Transcribe 3', 'pricing' => ['prompt' => '0.0000583333', 'completion' => '0'],
                'endpoints' => [['provider_name' => 'Mistral', 'provider_slug' => 'mistral/eu', 'output_modalities' => [['type' => 'transcription']]]],
            ],
            [
                // Priced per hour, like Azure's and MAI's transcription (the API gives "0.36" without its unit).
                'id' => 'example/hourly-transcribe', 'name' => 'Example: Hourly Transcribe', 'pricing' => ['prompt' => '0.36', 'completion' => '0'],
                'endpoints' => [['provider_name' => 'Example Cloud', 'provider_slug' => 'example-cloud', 'output_modalities' => [['type' => 'transcription']]]],
            ],
        ],
    ];

    /** Audio answered to /api/v1/audio/speech (a few bytes standing for an MP3), with SPEECH_GENERATION as its id. */
    public const string SPEECH_AUDIO = "ID3\x04\x00synthetic-mp3";

    public const string SPEECH_GENERATION = 'gen-tts-test-1';

    /** A failure "code" for a call that never reaches OpenRouter (DNS, timeout): a transport error, no HTTP answer. */
    public const int NETWORK_FAILURE = 0;

    /** Speech calls fail with this HTTP code (null: they succeed; NETWORK_FAILURE: OpenRouter cannot be reached). */
    public static ?int $speechFailure = null;

    /** Text answered to /api/v1/audio/transcriptions (with hesitations, which the harness removes), at TRANSCRIPTION_COST. */
    public const string TRANSCRIPTION_TEXT = 'Euh, combien font trois fois quatre ?';

    public const float TRANSCRIPTION_COST = 0.000285;

    /** Transcription calls fail with this HTTP code (null: they succeed; NETWORK_FAILURE: OpenRouter cannot be reached). */
    public static ?int $transcriptionFailure = null;

    /** @var array<string, float> exact costs /api/v1/generation knows, by generation id (others: 404, not there yet) */
    public static array $openRouterGenerations = [];

    /** Called with the method and URL of every request, before it is answered (to look at the caller's state then). */
    public static ?\Closure $onRequest = null;

    /** @var list<string|MockResponse> answers of OpenRouter's /api/v1/chat/completions, in order (a body starting with "data:" is a stream; a MockResponse as is: a 429…) */
    public static array $openRouterChat = [];

    /**
     * A non-streamed OpenRouter answer, with what OpenRouter adds: the provider and the exact cost (usage.cost).
     */
    public static function openRouterAnswer(string $text, float $cost, int $prompt = 1200, int $completion = 30): string
    {
        return json_encode([
            'id' => 'gen-test-1', 'model' => 'qwen/qwen4-max', 'provider' => 'Alibaba', 'object' => 'chat.completion',
            'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => $text], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => $prompt, 'completion_tokens' => $completion, 'total_tokens' => $prompt + $completion, 'cost' => $cost, 'prompt_tokens_details' => ['cached_tokens' => 1000]],
        ], \JSON_THROW_ON_ERROR);
    }

    /**
     * The same answer streamed: text chunks, then OpenRouter's trailing chunk carrying the usage and the cost.
     */
    public static function openRouterStream(string $text, float $cost): string
    {
        $chunk = static fn (array $data): string => 'data: '.json_encode(['id' => 'gen-test-2', 'model' => 'qwen/qwen4-max', 'provider' => 'Alibaba', 'object' => 'chat.completion.chunk'] + $data, \JSON_THROW_ON_ERROR)."\n\n";

        return $chunk(['choices' => [['index' => 0, 'delta' => ['role' => 'assistant', 'content' => $text], 'finish_reason' => null]]])
            .$chunk(['choices' => [['index' => 0, 'delta' => ['content' => ''], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => 900, 'completion_tokens' => 12, 'total_tokens' => 912, 'cost' => $cost]])
            ."data: [DONE]\n\n";
    }

    public static function reset(): void
    {
        self::$requests = [];
        self::$loaded = ['qwen3:14b'];
        self::$stored = [];
        self::$pull = null;
        self::$pulledWithTools = true;
        self::$ollamaDown = false;
        self::$duringPull = null;
        self::$registry = null;
        self::$registryDown = false;
        self::$loadedVram = [];
        self::$chat = [];
        self::$bash = [];
        self::$openRouterModels = self::OPEN_ROUTER_MODELS;
        self::$openRouterEndpoints = self::OPEN_ROUTER_ENDPOINTS;
        self::$openRouterVoiceModels = self::OPEN_ROUTER_VOICE_MODELS;
        self::$speechFailure = null;
        self::$transcriptionFailure = null;
        self::$openRouterGenerations = [];
        self::$openRouterChat = [];
        self::$wikimedia = null;
        self::$onRequest = null;
    }

    /**
     * @param array<string, mixed> $options
     */
    public function __invoke(string $method, string $url, array $options = []): ResponseInterface
    {
        $body = $options['body'] ?? '';
        if (self::$onRequest instanceof \Closure) {
            (self::$onRequest)($method, $url);
        }
        self::$requests[] = ['method' => $method, 'url' => $url, 'body' => \is_string($body) ? $body : '', 'max_duration' => $options['max_duration'] ?? null, 'timeout' => $options['timeout'] ?? null];

        if (Image\FakeWikimedia::serves($url)) {
            return self::$wikimedia instanceof Image\FakeWikimedia ? (self::$wikimedia)($method, $url, $options) : new MockResponse('{}');
        }
        if (self::$ollamaDown && str_starts_with($url, 'http://ollama:11434/')) {
            return new MockResponse('', ['error' => 'Could not resolve host: ollama']);
        }
        if (str_ends_with($url, '/api/ps')) {
            return new MockResponse(json_encode(['models' => array_map(static fn (string $name): array => ['name' => $name, 'size_vram' => self::$loadedVram[$name] ?? 0], self::$loaded)], \JSON_THROW_ON_ERROR));
        }

        // A model's manifest at Ollama's registry: "library/qwen3/manifests/0.6b" is qwen3:0.6b.
        if (1 === preg_match('#^https://registry\.ollama\.ai/v2/(?:library/)?(.+)/manifests/(.+)$#', $url, $match)) {
            $size = null === self::$registry ? 1_000_000_000 : self::$registry[$match[1].':'.$match[2]] ?? null;
            if (self::$registryDown) {
                return new MockResponse('', ['http_code' => 503]);
            }

            return null === $size
                ? new MockResponse('{"errors":[{"code":"MANIFEST_UNKNOWN"}]}', ['http_code' => 404])
                : new MockResponse(json_encode(['schemaVersion' => 2, 'layers' => [['mediaType' => 'application/vnd.ollama.image.model', 'size' => $size], ['mediaType' => 'application/vnd.ollama.image.template', 'size' => 1700]]], \JSON_THROW_ON_ERROR));
        }
        if (str_ends_with($url, '/api/tags')) {
            return new MockResponse(json_encode(['models' => array_map(
                static fn (string $name, array $model): array => ['name' => $name, 'model' => $name, 'size' => $model['size'], 'capabilities' => $model['tools'] ? ['completion', 'tools'] : ['completion']],
                array_keys(self::$stored),
                self::$stored,
            )], \JSON_THROW_ON_ERROR));
        }
        if (str_ends_with($url, '/api/pull')) {
            $model = $this->modelOf($body);
            if (self::$duringPull instanceof \Closure) {
                (self::$duringPull)();
            }
            if (null !== self::$pull) {
                return new MockResponse(self::$pull);
            }
            self::$stored[$model] = ['size' => 3000, 'tools' => self::$pulledWithTools];

            return new MockResponse(implode("\n", [
                '{"status":"pulling manifest"}',
                '{"status":"pulling 7f40","digest":"sha256:7f40","total":3000,"completed":1000}',
                '{"status":"pulling 7f40","digest":"sha256:7f40","total":3000,"completed":3000}',
                '{"status":"success"}',
            ])."\n");
        }
        if (str_ends_with($url, '/api/delete')) {
            $model = $this->modelOf($body);
            if (!isset(self::$stored[$model])) {
                return new MockResponse('{"error":"model not found"}', ['http_code' => 404]);
            }
            unset(self::$stored[$model]);

            return new MockResponse('');
        }

        // The model's capabilities, asked by the Ollama catalog before a chat call.
        if (str_ends_with($url, '/api/show')) {
            return new MockResponse(json_encode(['capabilities' => ['completion', 'tools', 'thinking']], \JSON_THROW_ON_ERROR));
        }
        if (str_ends_with($url, '/api/v1/models')) {
            return null === self::$openRouterModels
                ? new MockResponse('', ['http_code' => 503])
                : new MockResponse(json_encode(['data' => self::$openRouterModels], \JSON_THROW_ON_ERROR));
        }
        if (str_ends_with($url, '/api/v1/audio/speech')) {
            return null === self::$speechFailure
                ? new MockResponse(self::SPEECH_AUDIO, ['response_headers' => ['content-type' => 'audio/mpeg', 'x-generation-id' => self::SPEECH_GENERATION]])
                : $this->failure(self::$speechFailure);
        }
        // A transcription comes with its exact cost (usage.cost), unlike speech.
        if (str_ends_with($url, '/api/v1/audio/transcriptions')) {
            return null === self::$transcriptionFailure
                ? new MockResponse(json_encode(['text' => self::TRANSCRIPTION_TEXT, 'usage' => ['seconds' => 3, 'cost' => self::TRANSCRIPTION_COST]], \JSON_THROW_ON_ERROR), ['response_headers' => ['content-type' => 'application/json', 'x-generation-id' => 'gen-stt-test-1']])
                : $this->failure(self::$transcriptionFailure);
        }
        // A generation's exact cost: OpenRouter knows a speech one only minutes after the call.
        if (1 === preg_match('#/api/v1/generation\?id=([^&]+)$#', $url, $match)) {
            $cost = self::$openRouterGenerations[urldecode($match[1])] ?? null;

            return null === $cost
                ? new MockResponse('{"error":{"message":"Generation not found","code":404}}', ['http_code' => 404])
                : new MockResponse(json_encode(['data' => ['id' => urldecode($match[1]), 'total_cost' => $cost, 'provider_name' => 'Mistral', 'native_tokens_prompt' => 900, 'native_tokens_completion' => 7, 'native_tokens_cached' => 100]], \JSON_THROW_ON_ERROR));
        }
        // The general catalogue filtered on a voice output: only the ids and prices are read.
        if (1 === preg_match('#/api/v1/models\?output_modalities=(speech|transcription)$#', $url, $match)) {
            return null === self::$openRouterVoiceModels
                ? new MockResponse('', ['http_code' => 503])
                : new MockResponse(json_encode(['data' => array_map(static fn (array $model): array => ['id' => $model['id'], 'pricing' => $model['pricing'] ?? []], self::$openRouterVoiceModels['speech' === $match[1] ? 'speech' : 'transcriptions'] ?? [])], \JSON_THROW_ON_ERROR));
        }
        if (1 === preg_match('#/api/v1/audio/(speech|transcriptions)/models$#', $url, $match)) {
            return null === self::$openRouterVoiceModels
                ? new MockResponse('', ['http_code' => 503])
                : new MockResponse(json_encode(['data' => self::$openRouterVoiceModels[$match[1]] ?? []], \JSON_THROW_ON_ERROR));
        }
        if (1 === preg_match('#/api/v1/models/(.+)/endpoints$#', $url, $match)) {
            return null === self::$openRouterEndpoints
                ? new MockResponse('', ['http_code' => 503])
                : new MockResponse(json_encode(['data' => ['id' => $match[1], 'endpoints' => self::$openRouterEndpoints[$match[1]] ?? []]], \JSON_THROW_ON_ERROR));
        }
        if (str_ends_with($url, '/api/v1/chat/completions') && [] !== self::$openRouterChat) {
            $answer = array_shift(self::$openRouterChat);
            if ($answer instanceof MockResponse) {
                return $answer;
            }

            return str_starts_with($answer, 'data:')
                ? new MockResponse($answer, ['response_headers' => ['content-type' => 'text/event-stream']])
                : new MockResponse($answer, ['response_headers' => ['content-type' => 'application/json']]);
        }
        // OpenRouter account (synthetic figures): credits bought and spent, the key's usage and limit.
        if (str_ends_with($url, '/api/v1/credits')) {
            return new MockResponse(json_encode(['data' => ['total_credits' => 10, 'total_usage' => 0.4]], \JSON_THROW_ON_ERROR));
        }
        if (str_ends_with($url, '/api/v1/key')) {
            return new MockResponse(json_encode(['data' => ['usage_monthly' => 0.25, 'limit' => 100, 'limit_remaining' => 99.6]], \JSON_THROW_ON_ERROR));
        }
        if (str_ends_with($url, '/api/chat') && [] !== self::$chat) {
            return new MockResponse(array_shift(self::$chat));
        }
        if (str_ends_with($url, '/bash') && [] !== self::$bash) {
            return new MockResponse(array_shift(self::$bash));
        }

        return new MockResponse('{}');
    }

    /**
     * The "model" field of an Ollama request body.
     */
    private function modelOf(mixed $body): string
    {
        $data = json_decode(\is_string($body) ? $body : '{}', true);

        return \is_array($data) && \is_string($data['model'] ?? null) ? $data['model'] : '';
    }

    private function failure(int $code): MockResponse
    {
        return self::NETWORK_FAILURE === $code
            ? new MockResponse('', ['error' => 'Could not resolve host: openrouter.ai'])
            : new MockResponse('{"error":{"message":"synthetic failure"}}', ['http_code' => $code]);
    }
}
