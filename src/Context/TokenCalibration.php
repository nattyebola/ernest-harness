<?php

declare(strict_types=1);

namespace App\Context;

use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * How many tokens a conversation weighs, from the provider's own counts as much as possible: as much real as
 * possible, as little estimate as possible.
 *
 * Every OpenRouter chat call is recorded with its size as sent (model_call.sent_chars, SentSize) and the tokens the
 * provider counted for it. Two things are learned from them:
 * - charsPerToken(): each model's characters per token over its last 30 days of calls without attachments, for what
 *   has not been sent yet (a model may read ~2.2 characters per token of French texts, where 3.5 is the default);
 * - correction(): what the conversation's last call really weighed minus what the estimate gives for it. Added to the
 *   estimate of the next call, the count becomes the real figure plus an estimate of what changed since (a command's
 *   output, a question, a summary that replaced messages: a negative difference).
 *
 * A local model is never recorded (and Ollama's count leaves out its cache): the estimate alone, at 3.5.
 */
final readonly class TokenCalibration
{
    // Below that many calls, a model's ratio is too noisy to replace the default.
    private const int MIN_CALLS = 20;
    // A ratio outside these bounds is a measurement gone wrong (a provider counting nothing, say), not a tokenizer.
    private const float MIN_RATIO = 1.5;
    private const float MAX_RATIO = 5.0;

    public function __construct(
        private Connection $connection,
        #[Target('openrouter.cache')]
        private CacheInterface $cache,
    ) {
    }

    public function of(?Uuid $conversation, ?string $model): Calibration
    {
        $charsPerToken = $this->charsPerToken($model);

        return new Calibration($charsPerToken, $this->correction($conversation, $model, $charsPerToken));
    }

    public function charsPerToken(?string $model): float
    {
        if (null === $model) {
            return TokenEstimator::CHARS_PER_TOKEN;
        }

        // Kept an hour: a ratio moves slowly, and the gauge reads it at every render.
        return $this->cache->get('chars_per_token.'.hash('xxh128', $model), function (ItemInterface $item) use ($model): float {
            $item->expiresAfter(3600);
            $row = $this->connection->fetchAssociative(
                "SELECT COUNT(*) AS calls, SUM(sent_chars) AS chars, SUM(prompt_tokens) AS tokens FROM model_call
                 WHERE model = ? AND kind = 'chat' AND NOT estimated AND sent_chars IS NOT NULL AND attachment_tokens = 0
                   AND prompt_tokens > 0 AND created_at > NOW() - INTERVAL '30 days'",
                [$model],
            );
            if (false === $row || $this->int($row['calls']) < self::MIN_CALLS || $this->int($row['tokens']) <= 0) {
                // Asked again sooner: a new model reaches its first calls within a few turns.
                $item->expiresAfter(300);

                return TokenEstimator::CHARS_PER_TOKEN;
            }

            return clamp($this->int($row['chars']) / $this->int($row['tokens']), self::MIN_RATIO, self::MAX_RATIO);
        });
    }

    /**
     * Real tokens minus estimated tokens for the conversation's last call to this model; 0 without one.
     */
    private function correction(?Uuid $conversation, ?string $model, float $charsPerToken): int
    {
        if (!$conversation instanceof Uuid || null === $model) {
            return 0;
        }
        // Never cached: it changes at every call, and the next call is decided on it.
        $row = $this->connection->fetchAssociative(
            "SELECT prompt_tokens, sent_chars, attachment_tokens FROM model_call
             WHERE conversation_id = ? AND model = ? AND kind = 'chat' AND sent_chars IS NOT NULL AND prompt_tokens > 0
             ORDER BY created_at DESC, id DESC LIMIT 1",
            [$conversation->toRfc4122(), $model],
        );
        if (false === $row) {
            return 0;
        }

        return $this->int($row['prompt_tokens']) - ((int) ceil($this->int($row['sent_chars']) / $charsPerToken) + $this->int($row['attachment_tokens']));
    }

    /**
     * DBAL gives PostgreSQL's integers and sums as ints or numeric strings.
     */
    private function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
