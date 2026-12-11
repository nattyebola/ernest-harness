<?php

declare(strict_types=1);

namespace App\Tests\Image;

use App\Image\Photo;
use App\Image\WikipediaImages;
use App\Wikipedia\WikipediaArticles;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;

/**
 * The photos of a subject: those of its Wikipedia article, then those of its Wikidata item, Featured pictures and
 * Quality images first in each group, photos under a free licence only.
 */
final class WikipediaImagesTest extends TestCase
{
    public function testTheArticleThenTheItemAssessedFirstInEachGroup(): void
    {
        $wikimedia = new FakeWikimedia(
            articles: ['fr' => ['Tour Eiffel' => [
                'lead' => 'Tour Eiffel.jpg',
                'item' => 'Q243',
                'images' => ['Arche.jpg', 'Blason.svg', 'Nuit.jpg', 'Tour Eiffel.jpg', 'Carte.png', 'Petite.jpg', 'Logo.jpg', 'Sommet.jpg'],
            ]]],
            items: ['Q243' => ['Tour Eiffel.jpg', 'Champ de Mars.jpg', 'Vue du Trocadéro.jpg']],
            files: [
                'Tour Eiffel.jpg' => FakeWikimedia::photo(license: 'pd', short: 'Public domain', assessments: 'quality|featured|valued|poty'),
                'Arche.jpg' => FakeWikimedia::photo(),
                'Blason.svg' => FakeWikimedia::photo(mime: 'image/svg+xml'),
                'Nuit.jpg' => FakeWikimedia::photo(assessments: 'quality'),
                'Carte.png' => FakeWikimedia::photo(mime: 'image/png'),
                'Petite.jpg' => FakeWikimedia::photo(width: 120),
                'Logo.jpg' => FakeWikimedia::photo(license: 'cc-by-nc-2.0', short: 'CC BY-NC 2.0'),
                'Sommet.jpg' => FakeWikimedia::photo(license: 'cc0', short: 'CC0', artist: null),
                'Champ de Mars.jpg' => FakeWikimedia::photo(),
                'Vue du Trocadéro.jpg' => FakeWikimedia::photo(assessments: 'featured'),
            ],
        );

        $found = $this->images($wikimedia)->find('Tour Eiffel', 'fr');

        self::assertNotNull($found);
        self::assertSame('Tour Eiffel', $found->title);
        self::assertSame(
            ['Tour_Eiffel.jpg', 'Nuit.jpg', 'Arche.jpg', 'Sommet.jpg', 'Vue_du_Trocadéro.jpg', 'Champ_de_Mars.jpg'],
            array_map(static fn (Photo $photo): string => substr($photo->source, \strlen('https://commons.wikimedia.org/wiki/File:')), $found->photos),
            'Article first (assessed photos first, the lead image among them), then the Wikidata item; no SVG, PNG, small image nor non-free licence; each photo once.',
        );

        $first = $found->photos[0];
        self::assertSame('https://thumb.wikimedia.org/wikipedia/commons/thumb/a/a8/Tour_Eiffel.jpg/960px-Tour_Eiffel.jpg', $first->url, 'Without Wikimedia\'s query.');
        self::assertSame([960, 720], [$first->width, $first->height]);
        self::assertSame('Public domain', $first->licence);
        self::assertSame('Jane & Co', $first->artist, 'Credits as plain text.');
        self::assertTrue($first->assessed);
        self::assertNull($found->photos[3]->artist);
    }

    public function testASubjectThatIsNotATitleIsSearched(): void
    {
        $wikimedia = new FakeWikimedia(
            articles: ['fr' => ['Okapi' => ['lead' => 'Okapi.jpg']]],
            search: ['fr' => ['un okapi dans la forêt' => 'Okapi']],
            files: ['Okapi.jpg' => FakeWikimedia::photo()],
        );

        $found = $this->images($wikimedia)->find('un okapi dans la forêt', 'fr');

        self::assertSame('Okapi', $found?->title);
        self::assertCount(1, $found->photos);
    }

    public function testADisambiguationPageIsNotAnArticle(): void
    {
        $wikimedia = new FakeWikimedia(
            articles: ['fr' => ['Mercure' => ['disambiguation' => true, 'lead' => 'Mercure.jpg'], 'Mercure (planète)' => ['lead' => 'Mercure.jpg']]],
            search: ['fr' => ['Mercure' => 'Mercure (planète)']],
            files: ['Mercure.jpg' => FakeWikimedia::photo()],
        );

        self::assertSame('Mercure (planète)', $this->images($wikimedia)->find('Mercure', 'fr')?->title);
    }

    public function testAPageOutsideTheArticlesIsNeverUsed(): void
    {
        // The sandbox, a user page: anyone may put any image there.
        $wikimedia = new FakeWikimedia(
            articles: ['fr' => ['Wikipédia:Bac à sable' => ['ns' => 4, 'lead' => 'Tout.jpg']]],
            files: ['Tout.jpg' => FakeWikimedia::photo()],
        );

        self::assertNull($this->images($wikimedia)->find('Wikipédia:Bac à sable', 'fr'));
    }

    public function testSeveralTitlesAtOnceAreOnlySearched(): void
    {
        $wikimedia = new FakeWikimedia(articles: ['fr' => ['Lion' => ['lead' => 'Lion.jpg']]], files: ['Lion.jpg' => FakeWikimedia::photo()]);

        self::assertNull($this->images($wikimedia)->find('Lion|Tigre', 'fr'));
        self::assertStringContainsString('generator=search', $wikimedia->requests[0]);
    }

    public function testACreditLinkElsewhereIsRefused(): void
    {
        $wikimedia = new FakeWikimedia(articles: ['fr' => ['Lion' => ['lead' => 'Lion.jpg']]], files: ['Lion.jpg' => FakeWikimedia::photo()]);
        $wikimedia->descriptionHost = 'wikimedia.org.evil.example';

        self::assertNull($this->images($wikimedia)->find('Lion', 'fr'));
    }

    public function testEnglishWhenTheReadersWikipediaHasNoPhoto(): void
    {
        $wikimedia = new FakeWikimedia(
            articles: ['fr' => ['Quokka' => ['images' => ['Icône.svg']]], 'en' => ['Quokka' => ['lead' => 'Quokka.jpg']]],
            files: ['Icône.svg' => FakeWikimedia::photo(mime: 'image/svg+xml'), 'Quokka.jpg' => FakeWikimedia::photo()],
        );

        $found = $this->images($wikimedia)->find('Quokka', 'fr');

        self::assertSame('https://thumb.wikimedia.org/wikipedia/commons/thumb/a/a8/Quokka.jpg/960px-Quokka.jpg', $found?->photos[0]->url);
    }

    public function testNothingFound(): void
    {
        self::assertNull($this->images(new FakeWikimedia())->find('Atlantide engloutie', 'fr'));
    }

    public function testAThumbnailElsewhereIsRefused(): void
    {
        $wikimedia = new FakeWikimedia(articles: ['fr' => ['Lion' => ['lead' => 'Lion.jpg']]], files: ['Lion.jpg' => FakeWikimedia::photo()]);
        $wikimedia->thumbnailHost = 'evil.example';

        self::assertNull($this->images($wikimedia)->find('Lion', 'fr'));
    }

    public function testAnAuthorsParagraphIsCutAfterAWord(): void
    {
        // As found under a real photo of an okapi.
        $artist = 'Une autre de mes images : Cette photographie a été prise par <a href="//commons.wikimedia.org/wiki/User:Example">Example</a> et publiée sous la licence ci-dessous.';
        $wikimedia = new FakeWikimedia(articles: ['fr' => ['Okapi' => ['lead' => 'Okapi.jpg']]], files: ['Okapi.jpg' => FakeWikimedia::photo(artist: $artist)]);

        $found = $this->images($wikimedia)->find('Okapi', 'fr');

        self::assertLessThanOrEqual(WikipediaImages::ARTIST_LENGTH + 1, mb_strlen($found?->photos[0]->artist ?? ''));
        self::assertSame('Une autre de mes images : Cette photographie a été prise par Example et publiée…', $found?->photos[0]->artist);
    }

    public function testWikimediaUnreachableThrows(): void
    {
        $wikimedia = new FakeWikimedia();
        $wikimedia->down = true;

        $this->expectException(TransportException::class);
        $this->images($wikimedia)->find('Lion', 'fr');
    }

    private function images(FakeWikimedia $wikimedia): WikipediaImages
    {
        $client = new MockHttpClient($wikimedia);

        return new WikipediaImages(new WikipediaArticles($client), $client);
    }
}
