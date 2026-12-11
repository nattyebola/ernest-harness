<?php

declare(strict_types=1);

namespace App\OpenRouter;

/**
 * What a 429 from OpenRouter tells: the per-minute limit, when known, and how long to wait.
 *
 * OpenRouter documents X-RateLimit-Limit / X-RateLimit-Reset (Unix time in ms) as response headers, sometimes copied
 * into the body (error.metadata.headers), with error.metadata.limit_source; Retry-After only when every provider
 * gave one. The limit of new accounts ("new-account-rpm") is not documented: its message is read as a last
 * resort ("limited to 20 requests per minute"). A limit that is not per minute (free models' daily cap) is not kept.
 */
final readonly class RateLimitNotice
{
    public function __construct(
        public ?int $perMinute,
        // Seconds, null when OpenRouter gives no hint.
        public ?float $wait,
        public string $message,
    ) {
    }

    /**
     * @param array<mixed> $headers lower-cased names, each with its list of values, as Symfony's HttpClient gives them
     */
    public static function from(array $headers, string $content, \DateTimeImmutable $now): self
    {
        try {
            $body = json_decode($content, true, flags: \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $body = null;
        }
        $error = \is_array($body) && \is_array($body['error'] ?? null) ? $body['error'] : [];
        $metadata = \is_array($error['metadata'] ?? null) ? $error['metadata'] : [];
        $copied = \is_array($metadata['headers'] ?? null) ? array_change_key_case($metadata['headers']) : [];
        $message = \is_string($error['message'] ?? null) ? $error['message'] : '';
        $source = \is_string($metadata['limit_source'] ?? null) ? $metadata['limit_source'] : '';

        $header = static fn (string $name): ?string => self::scalar(\is_array($headers[$name] ?? null) ? ($headers[$name][0] ?? null) : null) ?? self::scalar($copied[$name] ?? null);

        return new self(
            self::perMinute($header('x-ratelimit-limit'), $source.' '.$message),
            self::wait($header('retry-after'), $header('x-ratelimit-reset'), $now),
            $message,
        );
    }

    private static function perMinute(?string $limit, string $text): ?int
    {
        if (1 === preg_match('/limited to (\d+) requests? per minute/i', $text, $match)) {
            return max(1, (int) $match[1]);
        }
        $perMinute = 1 === preg_match('/per[ _-]?min|rpm/i', $text);

        return $perMinute && null !== $limit && ctype_digit($limit) && (int) $limit > 0 ? (int) $limit : null;
    }

    private static function wait(?string $retryAfter, ?string $reset, \DateTimeImmutable $now): ?float
    {
        if (null !== $retryAfter) {
            if (ctype_digit($retryAfter)) {
                return (float) $retryAfter;
            }
            $at = \DateTimeImmutable::createFromFormat(\DATE_RFC7231, $retryAfter);
            if (false !== $at) {
                return max(0.0, (float) ($at->getTimestamp() - $now->getTimestamp()));
            }
        }
        if (null !== $reset && ctype_digit($reset)) {
            return max(0.0, (int) $reset / 1000 - (float) $now->format('U.u'));
        }

        return null;
    }

    private static function scalar(mixed $value): ?string
    {
        return \is_string($value) || \is_int($value) ? trim((string) $value) : null;
    }
}
