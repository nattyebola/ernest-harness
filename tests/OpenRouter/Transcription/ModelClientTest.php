<?php

declare(strict_types=1);

namespace App\Tests\OpenRouter\Transcription;

use App\OpenRouter\Transcription\ModelClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The browser's MIME type becomes the short format OpenRouter's /api/v1/audio/transcriptions expects.
 */
final class ModelClientTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function formats(): iterable
    {
        yield 'Chrome, Firefox' => ['audio/webm;codecs=opus', 'webm'];
        yield 'webm detected as video' => ['video/webm', 'webm'];
        yield 'Safari' => ['audio/mp4', 'mp4'];
        yield 'mp3' => ['audio/mpeg', 'mp3'];
        yield 'wav' => ['audio/x-wav', 'wav'];
        yield 'm4a' => ['audio/x-m4a', 'm4a'];
        yield 'already short' => ['ogg', 'ogg'];
    }

    #[DataProvider('formats')]
    public function testFormat(string $type, string $format): void
    {
        self::assertSame($format, ModelClient::format($type));
    }
}
