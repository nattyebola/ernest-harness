<?php

declare(strict_types=1);

namespace App\OpenRouter;

use Symfony\AI\Agent\Attribute\AsInputProcessor;
use Symfony\AI\Agent\Input;
use Symfony\AI\Agent\InputProcessorInterface;

/**
 * Asks OpenRouter to cache the prompt of every agent call, at about a tenth of the input price when read
 * back. Two cache points: the top-level "cache_control" ("automatic caching") puts one on the last block, read back by
 * the next call of the same turn (after a command); CachedSystemMessageNormalizer puts one at the end of the system
 * prompt, read back by the next turns.
 *
 * Needed by the providers that cache only when asked (Anthropic, Gemini); harmless for those that cache by themselves
 * (Qwen, DeepSeek): with Haiku 5.5, Qwen4 Max, Gemini 3.8 Flash and DeepSeek v4.1 Flash, no request is refused and
 * every one reads from the cache from its second turn. Five minutes ("ephemeral"): the hour costs
 * twice the input price to write, worth it only for a conversation resumed after a longer pause.
 *
 * symfony/ai has no cache option for OpenRouter (only its anthropic and bedrock bridges): the generic client copies
 * every option it does not know into the request body (Completions\ModelClient::request()).
 * Agent calls only: a compaction summary is sent once, the cache write would cost more than it saves.
 */
#[AsInputProcessor(agent: 'ai.agent.open_router')]
final readonly class PromptCacheInputProcessor implements InputProcessorInterface
{
    public function processInput(Input $input): void
    {
        // "+": an explicit choice of the caller takes precedence.
        $input->setOptions($input->getOptions() + ['cache_control' => ['type' => 'ephemeral']]);
    }
}
