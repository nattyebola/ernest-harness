<?php

declare(strict_types=1);

namespace App\OpenRouter\Transcription;

use Symfony\AI\Platform\Model;

/**
 * A model of OpenRouter's transcription list (OpenRouterVoiceModels, type "transcription"), sent to
 * /api/v1/audio/transcriptions by this namespace's ModelClient: the bridge has no transcription client.
 */
final class TranscriptionModel extends Model
{
}
