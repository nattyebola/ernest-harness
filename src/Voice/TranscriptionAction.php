<?php

declare(strict_types=1);

namespace App\Voice;

/**
 * What happens to a question spoken into the microphone once transcribed: an
 * account's preference, sent right away by default.
 */
enum TranscriptionAction: string
{
    case Send = 'send';
    // Placed in the text area, to read and correct before sending.
    case Edit = 'edit';
}
