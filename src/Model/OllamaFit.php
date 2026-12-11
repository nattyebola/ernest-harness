<?php

declare(strict_types=1);

namespace App\Model;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The VRAM rule of the Ollama connectors: a model is downloaded only if it fits alone
 * in the VRAM Ollama may use, i.e. the GPU's total minus what other programs take (a desktop session can take a
 * few GB); the models Ollama holds count as free, since it unloads them for another one. So the number of Ollama
 * connectors is not capped, but none can hold a model the GPU cannot run without spilling to the processor.
 *
 * The need is an estimate: the files' size × ratio plus a fixed part, for the context (KV cache at
 * OLLAMA_CONTEXT_LENGTH) and the compute buffers, app.ollama_vram.
 */
final readonly class OllamaFit
{
    /** Size buckets of ollama.com's search (parameter "s"), in GB. */
    private const array LIBRARY_SIZES = [8, 16, 32, 64];

    /**
     * @param array{ratio: float, overhead_mib: int} $estimate
     */
    public function __construct(
        private GpuMemory $gpu,
        private OllamaMemory $ollama,
        private OllamaRegistry $registry,
        #[Autowire(param: 'app.ollama_vram')]
        private array $estimate,
    ) {
    }

    public function check(string $model): VramCheck
    {
        $size = $this->registry->sizeOf($model);
        if (false === $size) {
            return new VramCheck(VramCheck::UNKNOWN_MODEL);
        }
        if (null === $size) {
            return new VramCheck(VramCheck::REGISTRY_UNREACHABLE);
        }
        $need = $this->need($size);
        $available = $this->available();
        if (null === $available) {
            return new VramCheck(VramCheck::GPU_UNKNOWN, $size, $need);
        }

        return new VramCheck($need <= $available ? VramCheck::FITS : VramCheck::TOO_BIG, $size, $need, $available);
    }

    /**
     * Bytes of VRAM Ollama may use; null: no readable GPU.
     */
    public function available(): ?int
    {
        $vram = $this->gpu->vram();

        return null === $vram ? null : max(0, $vram['total'] - $vram['used'] + ($this->ollama->vramInUse() ?? 0));
    }

    /**
     * Address of Ollama's library filtered on what this GPU can hold: models that use tools (the terminal needs them),
     * downloadable, at most the size bucket of ollama.com's search (8, 16, 32, 64 GB) that does not exceed the GPU's
     * total VRAM (the GPU's limit, not the VRAM free now). Without a readable GPU, or one
     * under 8 GB, no size filter.
     */
    public function libraryUrl(): string
    {
        $url = 'https://ollama.com/search?c=tools&c=local';
        $total = $this->gpu->vram()['total'] ?? 0;
        $bucket = array_find(array_reverse(self::LIBRARY_SIZES), static fn (int $gigabytes): bool => $gigabytes * 1_000_000_000 <= $total);

        return null === $bucket ? $url : $url.'&s='.$bucket;
    }

    public function need(int $size): int
    {
        return (int) ceil($size * $this->estimate['ratio']) + $this->estimate['overhead_mib'] * 1024 * 1024;
    }
}
