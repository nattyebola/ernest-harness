<?php

declare(strict_types=1);

namespace App\Tests\OpenRouter;

use App\Model\ConnectorType;
use App\OpenRouter\VoicePrice;
use PHPUnit\Framework\TestCase;

/**
 * Prices of OpenRouter's voice models, whose unit the API does not give.
 */
final class VoicePriceTest extends TestCase
{
    public function testASpeechPriceIsPerCharacterReadAtAThousandAMinute(): void
    {
        $price = VoicePrice::fromApi(ConnectorType::Speech, ['prompt' => '0.000013', 'completion' => '0']);

        self::assertSame(VoicePrice::CHARACTER, $price?->unit);
        self::assertEqualsWithDelta(0.013, $price->perMinute(), 1e-9);
        self::assertEqualsWithDelta(13.0, $price->promptPerMillion(), 1e-9);
    }

    public function testATranscriptionPriceIsPerSecond(): void
    {
        $price = VoicePrice::fromApi(ConnectorType::Transcription, ['prompt' => '0.0000583333', 'completion' => '0']);

        self::assertSame(VoicePrice::SECOND, $price?->unit);
        self::assertEqualsWithDelta(0.0035, $price->perMinute(), 1e-6);
    }

    public function testATranscriptionPriceFromACentIsPerHour(): void
    {
        // Azure's "LLM speech": 0.36 $ an hour on its page, "0.36" in the API.
        $price = VoicePrice::fromApi(ConnectorType::Transcription, ['prompt' => '0.36', 'completion' => '0']);

        self::assertSame(VoicePrice::HOUR, $price?->unit);
        self::assertEqualsWithDelta(0.006, $price->perMinute(), 1e-9);
    }

    public function testAPriceWithACompletionIsPerTokenWithoutAPricePerMinute(): void
    {
        $price = VoicePrice::fromApi(ConnectorType::Speech, ['prompt' => '0.0000005', 'completion' => '0.000009']);

        self::assertSame(VoicePrice::TOKEN, $price?->unit);
        self::assertNull($price->perMinute());
        self::assertEqualsWithDelta(9.0, $price->completionPerMillion(), 1e-9);
    }

    public function testAMissingOrFreePriceIsNoPrice(): void
    {
        self::assertNull(VoicePrice::fromApi(ConnectorType::Speech, []));
        self::assertNull(VoicePrice::fromApi(ConnectorType::Speech, ['prompt' => '0', 'completion' => '0']));
        self::assertNull(VoicePrice::fromApi(ConnectorType::Transcription, ['prompt' => 'free']));
    }
}
