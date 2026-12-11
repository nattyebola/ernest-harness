<?php

declare(strict_types=1);

namespace App\Model;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The GPU's video memory, as the amdgpu driver shows it in sysfs (mem_info_vram_total / mem_info_vram_used): readable
 * from the php and worker containers without the GPU device. AMD only: another GPU gives null, and the
 * VRAM rule of the Ollama connectors then cannot apply.
 */
final readonly class GpuMemory
{
    public function __construct(
        /** Glob of the DRM devices, app.gpu_sysfs (a fixture directory in the tests). */
        #[Autowire(param: 'app.gpu_sysfs')]
        private string $devices,
    ) {
    }

    /**
     * @return array{total: int, used: int}|null bytes of the GPU with the most VRAM; null: no readable GPU
     */
    public function vram(): ?array
    {
        $best = null;
        // glob(): app.gpu_sysfs is a configured glob pattern (card[0-9]*), and Finder would walk sysfs's link loops.
        foreach (glob($this->devices, \GLOB_ONLYDIR) ?: [] as $device) {
            $total = $this->read($device.'/mem_info_vram_total');
            $used = $this->read($device.'/mem_info_vram_used');
            if (null !== $total && null !== $used && $total > ($best['total'] ?? 0)) {
                $best = ['total' => $total, 'used' => $used];
            }
        }

        return $best;
    }

    private function read(string $file): ?int
    {
        try {
            $value = trim(new Filesystem()->readFile($file));
        } catch (IOException) {
            return null;
        }

        return ctype_digit($value) ? (int) $value : null;
    }
}
