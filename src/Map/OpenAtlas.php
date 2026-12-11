<?php

declare(strict_types=1);

namespace App\Map;

/**
 * The layers one map has opened, each read once while it is drawn; dropped with the map.
 */
final class OpenAtlas
{
    /** @var array<string, AtlasLayer> */
    private array $layers = [];

    public function __construct(private readonly Atlas $atlas)
    {
    }

    public function layer(Layer $layer, Scale $scale = Scale::Large): AtlasLayer
    {
        return $this->layers[$layer->file($scale)] ??= $this->atlas->layer($layer, $scale);
    }
}
