<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Chat\TurnMarker;
use App\Entity\BankImage;
use App\Entity\Conversation;
use App\Entity\User;
use App\Image\Photo;
use App\Tests\UsesConnectors;
use App\User\UserManager;
use App\Workspace\Workspace;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\AI\Agent\MessageStore\MessageStoreInterface;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\DatePoint;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Uid\Uuid;

/**
 * Images in answers (docs/rendering.md): an ```image block of a final answer shows
 * the photos of a subject in a carousel, loaded by the browser from Wikimedia with their credits, or an image of the
 * workspace through the file manager's preview route.
 */
final class ImageTest extends WebTestCase
{
    use UsesConnectors;

    private KernelBrowser $client;
    private User $owner;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->owner = new User();
        $this->owner->setEmail('images@example.test');
        $this->owner->setLocale('en');
        $users = self::getContainer()->get(UserManager::class);
        $users->changePassword($this->owner, 'a-strong-password');
        $users->save($this->owner);
        $this->client->loginUser($this->owner);
    }

    public function testTheSubjectsPhotosInACarouselWithTheirCredits(): void
    {
        $this->photos('Eiffel Tower', [
            $this->photo('Eiffel_Tower.jpg', 'Benh Lieu Song', 'Public domain'),
            $this->photo('Arch.jpg', null, 'CC0'),
            $this->photo('Night.jpg', 'Jane & Co', 'CC BY-SA 4.0'),
        ]);
        [$crawler, $id] = $this->page("Here it is.\n\n```image\nsubject: eiffel  tower\ncaption: Built for the 1889 World's Fair\n```\n\nA tower of iron.");

        $figure = $crawler->filter('figure.markdown-image');
        self::assertCount(1, $figure);
        self::assertNotNull($figure->attr('data-live-ignore'), 'Live re-renders leave the photo the user went to.');
        self::assertSame('image-'.$id.'-2-figure', $figure->attr('id'));

        $carousel = $figure->filter('.carousel');
        self::assertSame('carousel', $carousel->attr('aria-roledescription'));
        self::assertSame('region', $carousel->attr('role'), 'A named region: a generic div\'s name is ignored.');
        self::assertNull($carousel->attr('data-bs-ride'), 'Never moves by itself.');
        $items = $carousel->filter('.carousel-item');
        self::assertCount(3, $items);
        self::assertSame(['carousel-item active', 'carousel-item', 'carousel-item'], $items->each(static fn (Crawler $item): string => (string) $item->attr('class')));
        self::assertSame('2 of 3', $items->eq(1)->attr('aria-label'));

        $image = $items->eq(0)->filter('img');
        self::assertSame('https://thumb.wikimedia.org/wikipedia/commons/thumb/a/a8/Eiffel_Tower.jpg/960px-Eiffel_Tower.jpg', $image->attr('src'), 'Loaded by the browser from Wikimedia.');
        self::assertSame('no-referrer', $image->attr('referrerpolicy'), 'Wikimedia never learns the conversation\'s address.');
        self::assertSame('lazy', $image->attr('loading'));
        self::assertSame(['960', '720'], [$image->attr('width'), $image->attr('height')]);
        self::assertSame('Built for the 1889 World\'s Fair', $image->attr('alt'));
        $enlarge = $items->eq(0)->filter('button.markdown-enlarge[data-enlarge="copy"][data-bs-target="#enlarge-modal"]');
        self::assertCount(1, $enlarge->filter('img'), 'Each photo is the button that enlarges it.');
        self::assertSame('Built for the 1889 World\'s Fair', $enlarge->attr('data-enlarge-title'));
        self::assertSame('Enlarge: ', $enlarge->filter('.visually-hidden')->text(normalizeWhitespace: false));

        self::assertSame('1 of 3 · Photo: Benh Lieu Song, Public domain — source (opens in a new tab)', trim((string) preg_replace('/\s+/', ' ', $items->eq(0)->filter('.markdown-image-credit')->text())));
        self::assertStringContainsString('Photo: CC0 —', $items->eq(1)->filter('.markdown-image-credit')->text(), 'No author named: the licence alone.');
        $source = $items->eq(2)->filter('.markdown-image-credit a');
        self::assertSame('https://commons.wikimedia.org/wiki/File:Night.jpg', $source->attr('href'));
        self::assertSame('_blank', $source->attr('target'));

        self::assertSame('Built for the 1889 World\'s Fair', $figure->filter('figcaption')->text());
        self::assertSame(['Previous photo', 'Next photo', 'Show the code'], $figure->filter('.markdown-figure-actions button')->each(static fn (Crawler $button): string => $button->text()));
        self::assertSame('#'.$carousel->attr('id'), $figure->filter('button[data-bs-slide="next"]')->attr('data-bs-target'));
        self::assertStringContainsString('subject: eiffel  tower', $figure->filter('.collapse pre')->text(normalizeWhitespace: false), 'The code as written.');
        self::assertStringContainsString('A tower of iron.', $crawler->filter('body')->text());
    }

    public function testOnePhotoHasNoCarouselButtons(): void
    {
        $this->photos('Okapi', [$this->photo('Okapi.jpg', 'Someone', 'CC BY 4.0')]);
        [$crawler] = $this->page("```image\nsubject: Okapi\n```");

        $figure = $crawler->filter('figure.markdown-image');
        self::assertSame('Okapi', $figure->filter('img')->attr('alt'), 'No caption: the article\'s title.');
        self::assertStringStartsWith('Photo: Someone, CC BY 4.0', trim($figure->filter('.markdown-image-credit')->text()), 'No position for a single photo.');
        self::assertSame(['Show the code'], $figure->filter('.markdown-figure-actions button')->each(static fn (Crawler $button): string => $button->text()));
    }

    public function testNoPhotoFoundNotLookedUpYetOrUnreadable(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist(BankImage::withoutPhotos('Atlantis', 'en', new DatePoint()));
        $entityManager->flush();

        [$crawler] = $this->page("```image\nsubject: Atlantis\n```\n\n```image\nsubject: Okapi\n```\n\n```image\nsubject: Lion\nfile: scratch/lion.png\n```");

        $notes = $crawler->filter('figure.markdown-image p.fst-italic')->each(static fn (Crawler $note): string => $note->text());
        self::assertSame(['No photo found for “Atlantis”.', 'The photo of “Okapi” is not available for now.', 'This image could not be read; here is its code.'], $notes);
        self::assertCount(0, $crawler->filter('figure.markdown-image img'));
        self::assertCount(3, $crawler->filter('figure.markdown-image pre'), 'The code under each note.');
    }

    public function testAnImageOfTheWorkspace(): void
    {
        [$crawler, , $conversation] = $this->page("```image\nfile: /work/scratch/square.png\ncaption: Your square\n```\n\n```image\nfile: scratch/gone.png\n```\n\n```image\nfile: scratch/page.png\n```", static function (string $scratch): void {
            new Filesystem()->dumpFile($scratch.'/square.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=', true));
            // An HTML page renamed .png is not an image.
            new Filesystem()->dumpFile($scratch.'/page.png', '<html><script>alert(1)</script></html>');
        });

        $figures = $crawler->filter('figure.markdown-image');
        $image = $figures->eq(0)->filter('img');
        $url = '/conversations/'.$conversation->getId()->toRfc4122().'/preview/scratch/square.png';
        self::assertSame($url, $image->attr('src'), 'Served by the file manager\'s preview route.');
        self::assertSame(['1', '1'], [$image->attr('width'), $image->attr('height')]);
        self::assertSame('Your square', $image->attr('alt'));
        self::assertNull($image->attr('referrerpolicy'), 'The site\'s own.');
        self::assertCount(0, $figures->eq(0)->filter('.carousel, .markdown-image-credit'));
        $enlarge = $figures->eq(0)->filter('button.markdown-enlarge[data-enlarge="copy"]');
        self::assertCount(1, $enlarge->filter('img'), 'The image is the button that enlarges it.');
        self::assertSame('Your square', $enlarge->attr('data-enlarge-title'));

        self::assertSame('The file scratch/gone.png is no longer there, or is not an image that can be shown.', $figures->eq(1)->filter('p')->text());
        self::assertSame('The file scratch/page.png is no longer there, or is not an image that can be shown.', $figures->eq(2)->filter('p')->text());

        $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'image/png');
    }

    public function testTheSitesPolicyAllowsWikimediasThumbnails(): void
    {
        [, , $conversation] = $this->page('Hello');
        $this->client->request('GET', '/conversations/'.$conversation->getId()->toRfc4122());

        $policy = (string) $this->client->getResponse()->headers->get('Content-Security-Policy');
        self::assertMatchesRegularExpression("#img-src 'self' data: https://thumb\.wikimedia\.org https://upload\.wikimedia\.org(;|$)#", $policy);
    }

    private function photo(string $file, ?string $artist, string $licence): Photo
    {
        return new Photo('https://thumb.wikimedia.org/wikipedia/commons/thumb/a/a8/'.$file.'/960px-'.$file, 960, 720, $artist, $licence, 'https://commons.wikimedia.org/wiki/File:'.$file);
    }

    /**
     * @param list<Photo> $photos
     */
    private function photos(string $subject, array $photos): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist(BankImage::withPhotos($subject, 'en', new DatePoint(), $subject, $photos));
        $entityManager->flush();
    }

    /**
     * @param (\Closure(string): void)|null $files writes the conversation's scratch/ (its absolute path)
     *
     * @return array{Crawler, string, Conversation} the page, the answer's message id, the conversation
     */
    private function page(string $answer, ?\Closure $files = null): array
    {
        $conversation = new Conversation(Uuid::v7(), $this->owner, 'Images', self::ollama());
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($conversation);
        $entityManager->flush();
        if ($files instanceof \Closure) {
            $files(self::getContainer()->get(Workspace::class)->directoryOf($this->owner).'/conversations/'.$conversation->getId()->toRfc4122());
        }
        $assistant = Message::ofAssistant($answer);
        self::getContainer()->get(MessageStoreInterface::class)->save(MessageBag::forId(
            $conversation->getId(),
            TurnMarker::question('Show me', '019a0000-0000-7000-8000-000000000002'),
            $assistant,
        ));

        $crawler = $this->client->request('GET', '/conversations/'.$conversation->getId()->toRfc4122());
        self::assertResponseIsSuccessful();

        return [$crawler, $assistant->getId()->toRfc4122(), $conversation];
    }
}
