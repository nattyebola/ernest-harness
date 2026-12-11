<?php

declare(strict_types=1);

namespace App\Tests\Markdown;

use App\Map\Atlas;
use App\Map\MapRenderer;
use App\Markdown\Block\AnswerBlocks;
use App\Markdown\Block\ChoicesBlock;
use App\Markdown\Block\DiagramBlock;
use App\Markdown\Block\FigureBlock;
use App\Markdown\Block\FormulaBlock;
use App\Markdown\Block\ImageBlock;
use App\Markdown\Block\MapBlock;
use App\Markdown\Block\SceneBlock;
use App\Repository\BankImageRepository;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Translation\IdentityTranslator;

/**
 * Every block type, for unit tests built without the container (AnswerBlocksTest checks it is the container's list).
 */
final class Blocks
{
    public static function all(): AnswerBlocks
    {
        return new AnswerBlocks([new ChoicesBlock(), new DiagramBlock(), new FigureBlock(), new FormulaBlock(), self::image(), self::map(), new SceneBlock()]);
    }

    /** Images whose photos are never found: a repository that knows none. */
    public static function image(): ImageBlock
    {
        $photos = new class extends BankImageRepository {
            public function __construct()
            {
            }

            public function ofSubject(string $subject, string $locale): null
            {
                return null;
            }
        };

        return new ImageBlock($photos, new IdentityTranslator());
    }

    /** Maps drawn on the committed atlas, names in French, kept in memory. */
    public static function map(string $locale = 'fr'): MapBlock
    {
        $atlas = new Atlas(new Filesystem(), \dirname(__DIR__, 2).'/'.Atlas::DIRECTORY);
        $translator = new IdentityTranslator();
        $translator->setLocale($locale);

        return new MapBlock(new MapRenderer($atlas), $atlas, new ArrayAdapter(), $translator, new NullLogger());
    }
}
