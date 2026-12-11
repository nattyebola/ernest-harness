<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Chat\TurnMarker;
use App\Entity\Conversation;
use App\Entity\User;
use App\Tests\UsesConnectors;
use App\User\UserManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\AI\Agent\MessageStore\MessageStoreInterface;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Uid\Uuid;

/**
 * Maps in answers: a ```map block of a final
 * answer is drawn by the server on the Natural Earth background and shown as an image with its legend.
 */
final class MapTest extends WebTestCase
{
    use UsesConnectors;

    private KernelBrowser $client;
    private User $owner;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->owner = new User();
        $this->owner->setEmail('maps@example.test');
        $this->owner->setLocale('en');
        $users = self::getContainer()->get(UserManager::class);
        $users->changePassword($this->owner, 'a-strong-password');
        $users->save($this->owner);
        $this->client->loginUser($this->owner);
    }

    public function testAMapIsAnImageWithItsLegend(): void
    {
        $crawler = $this->page(<<<'MD'
            Here is the Rhône.

            ```map
            title: The Rhône
            point: Lyon | where the Saône joins it
            point: Camargue (43.5, 4.6)
            line: Geneva, Lyon, Avignon (43.95, 4.81), Arles (43.68, 4.63) | the river
            highlight: Switzerland
            point: Atlantis
            ```

            A long river.
            MD);

        $map = $crawler->filter('figure.markdown-map');
        self::assertCount(1, $map);
        self::assertSame('The Rhône', $map->filter('figcaption')->text());
        $image = $map->filter('img.markdown-map-image');
        self::assertSame('Map: The Rhône (its places are listed under it)', $image->attr('alt'));
        self::assertSame('640', $image->attr('width'), 'Its place is kept while it decodes.');
        $svg = base64_decode(substr((string) $image->attr('src'), \strlen('data:image/svg+xml;base64,')), true);
        self::assertIsString($svg);
        self::assertStringStartsWith('<svg xmlns="http://www.w3.org/2000/svg"', $svg);
        self::assertStringContainsString('>SWITZERLAND</text>', $svg, 'Names in the reader\'s language.');

        self::assertSame(
            ['Switzerland', 'the river', '1Lyon — where the Saône joins it', '2Camargue'],
            $map->filter('.markdown-map-legend li')->each(static fn (Crawler $item): string => $item->text()),
        );
        self::assertSame('Place not found, not on the map: Atlantis.', $map->filter('p.fst-italic')->text());
        self::assertSame('Background: Natural Earth', $map->filter('.markdown-map-credit')->text());
        self::assertStringContainsString('title: The Rhône', $map->filter('.collapse pre[data-lang]')->text());
        self::assertStringContainsString('A long river.', $crawler->filter('.markdown-body, body')->text(), 'The text after the map.');

        // A click on the map, itself the button: full screen, titled by the map, with the image, its legend and the
        // missing places (assets/bootstrap/enlarge.js copies what data-enlarge-part marks); no "Enlarge" under it
        $enlarge = $map->filter('button.markdown-enlarge[data-enlarge="copy"][data-bs-target="#enlarge-modal"]');
        self::assertCount(1, $enlarge->filter('img.markdown-map-image'), 'The map is the button.');
        self::assertSame('Enlarge:', $enlarge->filter('.visually-hidden')->text(), 'Named "Enlarge:" and the map\'s alt text.');
        self::assertSame('The Rhône', $enlarge->attr('data-enlarge-title'));
        self::assertSame(['Show the code'], $map->filter('.markdown-figure-actions button')->each(static fn (Crawler $button): string => $button->text()));
        self::assertSame(['img', 'ul', 'p'], $map->filter('[data-enlarge-part]')->each(static fn (Crawler $part): string => $part->nodeName()));
        self::assertCount(1, $crawler->filter('#enlarge-modal .modal-fullscreen'));
    }

    public function testAnUnreadableMapShowsItsCode(): void
    {
        $crawler = $this->page("```map\ncity: Lyon\n```");

        $map = $crawler->filter('figure.markdown-map');
        self::assertCount(0, $map->filter('img'));
        self::assertSame('This map could not be read; here is its code.', $map->filter('p')->text());
        self::assertStringContainsString('city: Lyon', $map->filter('pre')->text());
    }

    private function page(string $answer): Crawler
    {
        $conversation = new Conversation(Uuid::v7(), $this->owner, 'Maps', self::ollama());
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($conversation);
        $entityManager->flush();
        self::getContainer()->get(MessageStoreInterface::class)->save(MessageBag::forId(
            $conversation->getId(),
            TurnMarker::question('Show me the Rhône', '019a0000-0000-7000-8000-000000000002'),
            Message::ofAssistant($answer),
        ));

        $crawler = $this->client->request('GET', '/conversations/'.$conversation->getId()->toRfc4122());
        self::assertResponseIsSuccessful();

        return $crawler;
    }
}
