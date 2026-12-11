<?php

declare(strict_types=1);

namespace App\Markdown\Block;

use App\Scene\SceneRequest;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * 3D scenes written by the model as a fenced ```scene block (docs/rendering.md): a few general shapes, positions and
 * rotations as formulas of the time.
 *
 * Read here (SceneRequest: an unreadable block is sent back to the model by Chat\Guard\UndrawableScenes and shown as
 * code), drawn by the browser with three.js (scene_controller.js, which receives the scene already read as JSON and
 * never reads the model's text): still in the bubble, turned and zoomed full screen, moving only after "Play".
 */
final readonly class SceneBlock implements ServerBlock
{
    public const string LANGUAGE = 'scene';

    public function language(): string
    {
        return self::LANGUAGE;
    }

    public function spoken(string $code): array
    {
        $title = SceneRequest::parse($code)?->title;

        return [new TranslatableMessage('speech.scene', ['title' => $title ?? '', 'titled' => null === $title ? 'no' : 'yes'])];
    }

    /** The stage is 4:3 (app.css, .markdown-scene-stage), then its title, its labels and "Show the code". */
    public function placeholder(string $code): Placeholder
    {
        return new Placeholder(new TranslatableMessage('chat.pending.scene'), 4 / 3, 3, '40rem');
    }

    /** Always a scene: an unreadable block is still cut out, its code shown under a note. */
    public function read(string $code): SceneView
    {
        return new SceneView(SceneRequest::parse($code));
    }

    public function template(): string
    {
        return 'chat/_scene.html.twig';
    }
}
