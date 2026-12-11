<?php

declare(strict_types=1);

namespace App\Markdown;

use League\CommonMark\Environment\EnvironmentBuilderInterface;
use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Extension\ExtensionInterface;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * A Markdown link's title (`[text](url "Title")`) becomes a Bootstrap tooltip (data-bs-title), never a title attribute,
 * which the browser draws out of reach of the account's theme (everything through Bootstrap;
 * assets/bootstrap/tooltips.js). Images are links too (ImageLinkRenderer), and do the same there.
 */
#[AutoconfigureTag('twig.markdown.league_extension')]
final readonly class TooltipTitlesExtension implements ExtensionInterface
{
    public function register(EnvironmentBuilderInterface $environment): void
    {
        $environment->addEventListener(DocumentParsedEvent::class, static function (DocumentParsedEvent $event): void {
            foreach ($event->getDocument()->iterator() as $node) {
                if (!$node instanceof Link || null === ($title = $node->getTitle()) || '' === $title) {
                    continue;
                }
                // CommonMark's LinkRenderer writes getTitle() as title=: emptied, it writes the node's attributes only.
                $node->setTitle(null);
                $node->data->set('attributes/data-bs-toggle', 'tooltip');
                $node->data->set('attributes/data-bs-title', $title);
            }
        });
    }
}
