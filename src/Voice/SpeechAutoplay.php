<?php

declare(strict_types=1);

namespace App\Voice;

/**
 * When an answer is read aloud without a click on its 🔊: an account's preference,
 * by default after a question spoken into the microphone.
 */
enum SpeechAutoplay: string
{
    case Never = 'never';
    // Only after a question spoken into the microphone.
    case Microphone = 'microphone';
    case Always = 'always';
}
