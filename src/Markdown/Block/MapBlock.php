<?php

declare(strict_types=1);

namespace App\Markdown\Block;

use App\Map\Atlas;
use App\Map\MapRenderer;
use App\Map\MapRequest;
use App\Map\Viewport;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Maps written by the model as a fenced ```map block: places named or given by their coordinates, drawn by the server
 * on a Natural Earth background (App\Map\MapRenderer), shown as `<img src="data:image/svg+xml;base64,…">` like the
 * figures (FigureBlock): no script, nothing loaded from a third party. A numbered legend under it.
 *
 * Drawing a map takes a few hundred milliseconds: each one is kept (pool `maps.cache`) by its code, the language of
 * its names, the atlas' release and the drawing's version (MapRenderer::VERSION), since every render of the
 * conversation reads its blocks again. Kept a day: the pool lives in Valkey, which deletes expired maps itself.
 */
final readonly class MapBlock implements ServerBlock
{
    public const string LANGUAGE = 'map';

    public function __construct(
        private MapRenderer $renderer,
        private Atlas $atlas,
        #[Autowire(service: 'maps.cache')] private CacheInterface $cache,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
    ) {
    }

    public function language(): string
    {
        return self::LANGUAGE;
    }

    public function spoken(string $code): array
    {
        $title = MapRequest::parse($code)?->title;

        return [new TranslatableMessage('speech.map', ['title' => $title ?? '', 'titled' => null === $title ? 'no' : 'yes'])];
    }

    /**
     * A map's height follows its frame, unknown before it is drawn: about square (a country on Mercator; France:
     * 286 × 276 px), then its title, legend and credit as four lines.
     */
    public function placeholder(string $code): Placeholder
    {
        return new Placeholder(new TranslatableMessage('chat.pending.map'), 1.0, 4, '40rem');
    }

    /**
     * Always a map: an unreadable block is still cut out, its code shown under a note.
     */
    public function read(string $code): MapView
    {
        $request = MapRequest::parse($code);
        if (!$request instanceof MapRequest) {
            return new MapView();
        }
        $locale = $this->translator->getLocale();
        $key = 'map.'.hash('xxh128', $this->atlas->version()."\n".MapRenderer::VERSION."\n".$locale."\n".$code);

        try {
            return $this->cache->get($key, function () use ($request, $locale): MapView {
                $map = $this->renderer->render($request, $locale);

                return new MapView(
                    'data:image/svg+xml;base64,'.base64_encode($map->svg),
                    Viewport::WIDTH,
                    $map->height,
                    $map->title,
                    $map->legend,
                    $map->missing,
                );
            });
        } catch (\Throwable $exception) {
            // A map that fails to draw must not take the conversation down with it: its code is shown instead.
            $this->logger->error('Map not drawn: {message}', ['message' => $exception->getMessage(), 'exception' => $exception]);

            return new MapView();
        }
    }

    /** The map as an image, its legend under it, "Show the code". */
    public function template(): string
    {
        return 'chat/_map.html.twig';
    }
}
