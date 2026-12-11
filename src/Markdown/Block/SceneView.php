<?php

declare(strict_types=1);

namespace App\Markdown\Block;

use App\Scene\SceneRequest;

/**
 * A ```scene block as the page shows it (SceneBlock): the scene read, for the browser to draw; or nothing when the
 * block is unreadable (its code is then shown under a note).
 */
final readonly class SceneView
{
    public function __construct(
        public ?SceneRequest $scene = null,
    ) {
    }

    public function drawable(): bool
    {
        return $this->scene instanceof SceneRequest;
    }
}
