<?php

declare(strict_types=1);

namespace App\Model;

/**
 * Whether an Ollama model fits in the GPU's free memory (OllamaFit): each model must fit
 * alone (Ollama swaps models when another one is asked for).
 */
final readonly class VramCheck
{
    public const string FITS = 'fits';
    public const string TOO_BIG = 'too_big';
    public const string UNKNOWN_MODEL = 'unknown_model';
    public const string REGISTRY_UNREACHABLE = 'registry_unreachable';
    // No readable GPU (not AMD, or no sysfs): the rule cannot apply, the download is allowed.
    public const string GPU_UNKNOWN = 'gpu_unknown';

    public function __construct(
        public string $verdict,
        /** Bytes the model's files weigh; null when unknown. */
        public ?int $size = null,
        /** Bytes the model is estimated to need in VRAM, its context included. */
        public ?int $need = null,
        /** Bytes of VRAM Ollama may use (the GPU's, minus what other programs take). */
        public ?int $available = null,
    ) {
    }

    public function allows(): bool
    {
        return self::FITS === $this->verdict || self::GPU_UNKNOWN === $this->verdict;
    }
}
