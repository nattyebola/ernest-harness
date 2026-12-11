<?php

declare(strict_types=1);

namespace App\Context;

/**
 * What turns an estimate into a count for one conversation and model (TokenCalibration::of()): the model's
 * characters per token, and the gap measured on the conversation's last call, in tokens.
 */
final readonly class Calibration
{
    public function __construct(
        public float $charsPerToken = TokenEstimator::CHARS_PER_TOKEN,
        public int $correction = 0,
    ) {
    }
}
