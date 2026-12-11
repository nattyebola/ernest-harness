<?php

declare(strict_types=1);

namespace App\OpenRouter;

use App\Model\ConnectorType;

/**
 * The price of a speech or transcription model at OpenRouter, as its API gives it ("prompt", "completion"), with the
 * unit inferred: the API does not give it, the model's page does:
 *  - speech: per character of text read, or per token when "completion" is set (Gemini: audio tokens out);
 *  - transcription: per second of audio, per hour for a few (Azure, MAI: "0.36", "0.1"), or per token when
 *    "completion" is set (Gemini). No model costs a cent per second: a price from 0.01 is per hour.
 * Shown to the admin when choosing a voice model (VoiceConnectorList); an estimate, never what is billed.
 */
final readonly class VoicePrice
{
    public const string CHARACTER = 'character';
    public const string SECOND = 'second';
    public const string HOUR = 'hour';
    public const string TOKEN = 'token';

    /** French read at a normal pace: 334 characters in 20 s (Voxtral). */
    public const int CHARACTERS_PER_MINUTE = 1000;

    /** A transcription price from this one (in dollars) is per hour, not per second (see above). */
    private const float HOURLY_FROM = 0.01;

    private function __construct(
        public float $prompt,
        public float $completion,
        public string $unit,
    ) {
    }

    /**
     * From a "pricing" object of the API; null when it holds no usable price.
     *
     * @param array<mixed> $pricing
     */
    public static function fromApi(ConnectorType $type, array $pricing): ?self
    {
        $prompt = is_numeric($pricing['prompt'] ?? null) ? (float) $pricing['prompt'] : null;
        $completion = is_numeric($pricing['completion'] ?? null) ? (float) $pricing['completion'] : 0.0;
        if (null === $prompt || ($prompt <= 0.0 && $completion <= 0.0)) {
            return null;
        }

        $unit = match (true) {
            $completion > 0.0 => self::TOKEN,
            ConnectorType::Speech === $type => self::CHARACTER,
            $prompt >= self::HOURLY_FROM => self::HOUR,
            default => self::SECOND,
        };

        return new self($prompt, $completion, $unit);
    }

    /**
     * Dollars per minute of speech read or transcribed; null for a price per token (how many tokens a minute takes is
     * not published).
     */
    public function perMinute(): ?float
    {
        return match ($this->unit) {
            self::CHARACTER => $this->prompt * self::CHARACTERS_PER_MINUTE,
            self::SECOND => $this->prompt * 60,
            self::HOUR => $this->prompt / 60,
            default => null,
        };
    }

    /**
     * Dollars per million of the unit (characters, tokens in); "completion" per million tokens out for a token price.
     */
    public function promptPerMillion(): float
    {
        return $this->prompt * 1_000_000;
    }

    public function completionPerMillion(): float
    {
        return $this->completion * 1_000_000;
    }
}
