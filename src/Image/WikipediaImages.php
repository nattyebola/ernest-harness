<?php

declare(strict_types=1);

namespace App\Image;

use App\Wikipedia\WikimediaJson;
use App\Wikipedia\WikipediaArticles;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The photos of a subject (docs/rendering.md): those of its Wikipedia article, then
 * those of its Wikidata item (P18), in the reader's language, else in English. The article is the one
 * App\Wikipedia\WikipediaArticles::find() resolves, as for the model's wikipedia command. In each group, Commons' Featured
 * pictures and Quality images first; in the article's, its lead image first among its peers.
 *
 * The content filter: only images Wikipedia's or Wikidata's editors chose for the subject, never a search of all of
 * Commons (not moderated). Photos only (JPEG, WebP, TIFF of 300 px or more: no icon, flag nor map, which
 * are SVG or PNG), licences on a list (public domain, CC0, CC BY, CC BY-SA) so the credits shown are enough.
 * Nothing Wikimedia answers ever reaches the model (no prompt injection through it): only the page shows it.
 *
 * Only the worker calls this (BankImages::prepare(), at the end of a turn): never a page while it renders. The
 * browser then loads the thumbnails from Wikimedia (THUMBNAIL_HOSTS).
 */
final readonly class WikipediaImages
{
    /** One of Wikimedia's standard thumbnail widths: enough for "Enlarge" on a laptop. */
    public const int WIDTH = 960;

    /** Photos per subject at most: the carousel shows them all. */
    public const int MAX_PHOTOS = 50;

    /** Characters of an author's name shown under a photo at most: some authors write a paragraph there. */
    public const int ARTIST_LENGTH = 80;

    /** Thumbnails the API scales per request at most. */
    private const int BATCH = 50;

    /** Files looked at per subject: articles hold many icons and maps, left out. */
    private const int MAX_FILES = 2 * self::BATCH;

    private const int MIN_WIDTH = 300;

    private const array PHOTO_TYPES = ['image/jpeg', 'image/webp', 'image/tiff'];

    /** Licences whose credits are enough to show an image: public domain, CC0, CC BY, CC BY-SA (any version). */
    private const string FREE_LICENCE = '/^(?:pd|cc0|cc-by(?:-sa)?-\d[\w.-]*)$/';

    /** Where Wikimedia serves its thumbnails (thumb. since 2026; the CSP's img-src allows the same hosts). */
    public const array THUMBNAIL_HOSTS = ['thumb.wikimedia.org', 'upload.wikimedia.org'];

    public function __construct(
        private WikipediaArticles $articles,
        #[Target('wikimedia.client')]
        private HttpClientInterface $wikimediaClient,
    ) {
    }

    /**
     * The photos of a subject, or null when Wikipedia has none that can be shown.
     *
     * @throws ExceptionInterface when Wikimedia cannot be reached or answers an error: try again later
     */
    public function find(string $subject, string $locale): ?SubjectPhotos
    {
        foreach (WikipediaArticles::languages($locale) as $language) {
            $article = $this->articles->find($language, $subject);
            if (!$article instanceof \App\Wikipedia\WikipediaArticle) {
                continue;
            }

            $inArticle = array_values(array_unique(array_filter([$article->lead, ...$this->articleFiles($language, $article->title)])));
            $ofItem = null === $article->item ? [] : $this->itemFiles($article->item);
            $photos = $this->photos($language, \array_slice(array_values(array_unique([...$inArticle, ...$ofItem])), 0, self::MAX_FILES));

            $ordered = [...$this->assessedFirst($inArticle, $photos), ...$this->assessedFirst(array_diff($ofItem, $inArticle), $photos)];
            if ([] !== $ordered) {
                return new SubjectPhotos($article->title, \array_slice($ordered, 0, self::MAX_PHOTOS));
            }
        }

        return null;
    }

    /**
     * The files an article shows, in the order the API lists them.
     *
     * @return list<string> names without their namespace
     */
    private function articleFiles(string $language, string $title): array
    {
        $page = $this->articles->pages($language, ['titles' => $title, 'prop' => 'images', 'imlimit' => 'max'])[0] ?? null;

        return $this->names(WikimediaJson::at($page, 'images'), static fn (mixed $image): ?string => WikimediaJson::text($image, 'title'), $this->withoutNamespace(...));
    }

    /**
     * The images of a Wikidata item (P18: the image its editors chose for it).
     *
     * @return list<string>
     */
    private function itemFiles(string $item): array
    {
        $data = $this->wikimediaClient->request('GET', 'https://www.wikidata.org/w/api.php', [
            'query' => ['action' => 'wbgetclaims', 'entity' => $item, 'property' => 'P18', 'format' => 'json'],
        ])->toArray();

        return $this->names(WikimediaJson::at($data, 'claims', 'P18'), static fn (mixed $claim): ?string => WikimediaJson::text($claim, 'mainsnak', 'datavalue', 'value'), $this->name(...));
    }

    /**
     * The names a list of the API's entries holds.
     *
     * @param \Closure(mixed): ?string $read  the name in an entry, if any
     * @param \Closure(string): string $clean the name as the APIs agree on it
     *
     * @return list<string>
     */
    private function names(mixed $entries, \Closure $read, \Closure $clean): array
    {
        $names = [];
        foreach (\is_array($entries) ? $entries : [] as $entry) {
            $name = $read($entry);
            if (null !== $name) {
                $names[] = $clean($name);
            }
        }

        return $names;
    }

    /**
     * The files that are photos one may show, by name.
     *
     * @param list<string> $names
     *
     * @return array<string, Photo>
     */
    private function photos(string $language, array $names): array
    {
        $photos = [];
        foreach (array_chunk($names, self::BATCH) as $batch) {
            $pages = $this->articles->pages($language, [
                'titles' => implode('|', array_map(static fn (string $name): string => 'File:'.$name, $batch)),
                'prop' => 'imageinfo',
                'iiprop' => 'url|mime|size|extmetadata',
                'iiurlwidth' => self::WIDTH,
                'iiextmetadatafilter' => 'Artist|LicenseShortName|License|Assessments',
                'iiextmetadatalanguage' => $language,
            ]);
            foreach ($pages as $page) {
                $title = WikimediaJson::text($page, 'title');
                $photo = null === $title ? null : $this->photo(WikimediaJson::at($page, 'imageinfo', 0));
                if (null !== $title && $photo instanceof Photo) {
                    $photos[$this->withoutNamespace($title)] = $photo;
                }
            }
        }

        return $photos;
    }

    /** A file's image information as a Photo, if it is one the page may show. */
    private function photo(mixed $info): ?Photo
    {
        $thumbnail = WikimediaJson::text($info, 'thumburl');
        $url = null === $thumbnail ? null : $this->thumbnail($thumbnail);
        $width = WikimediaJson::at($info, 'thumbwidth');
        $height = WikimediaJson::at($info, 'thumbheight');
        $originalWidth = WikimediaJson::at($info, 'width');
        $source = WikimediaJson::text($info, 'descriptionurl');
        $source = null === $source ? null : $this->descriptionPage($source);
        $licence = $this->metadata($info, 'LicenseShortName');
        if (!\in_array(WikimediaJson::at($info, 'mime'), self::PHOTO_TYPES, true) || !\is_int($originalWidth) || $originalWidth < self::MIN_WIDTH
            || null === $url || !\is_int($width) || !\is_int($height) || null === $source || null === $licence
            || 1 !== preg_match(self::FREE_LICENCE, mb_strtolower($this->metadata($info, 'License') ?? ''))) {
            return null;
        }
        $assessments = explode('|', mb_strtolower($this->metadata($info, 'Assessments') ?? ''));

        return new Photo($url, $width, $height, $this->metadata($info, 'Artist', self::ARTIST_LENGTH), $licence, $source, [] !== array_intersect($assessments, ['featured', 'quality']));
    }

    /**
     * The photos of these files, in their order, Featured pictures and Quality images first.
     *
     * @param array<string>        $names
     * @param array<string, Photo> $photos
     *
     * @return list<Photo>
     */
    private function assessedFirst(array $names, array $photos): array
    {
        $found = array_values(array_filter(array_map(static fn (string $name): ?Photo => $photos[$name] ?? null, $names)));

        return [...array_filter($found, static fn (Photo $photo): bool => $photo->assessed), ...array_filter($found, static fn (Photo $photo): bool => !$photo->assessed)];
    }

    /**
     * A field of the file's metadata as plain text: Wikimedia gives HTML (a link to the author's page), the page shows
     * text. strip_tags() since the text goes through Twig's escaping anyway: only the markup has to go. Longer than
     * $length (an author's field may be a whole paragraph): cut after a word, with an ellipsis; the file's page, linked
     * under the photo, says it all.
     */
    private function metadata(mixed $info, string $field, int $length = 300): ?string
    {
        $value = WikimediaJson::text($info, 'extmetadata', $field, 'value');
        if (null === $value) {
            return null;
        }
        $text = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($value), \ENT_QUOTES | \ENT_HTML5, 'UTF-8')) ?? '');
        if (mb_strlen($text) > $length) {
            $cut = mb_substr($text, 0, $length);
            $space = mb_strrpos($cut, ' ');
            $text = rtrim(false === $space ? $cut : mb_substr($cut, 0, $space), ' ,;:.').'…';
        }

        return '' === $text ? null : $text;
    }

    /**
     * A thumbnail's address as the browser loads it: https on one of Wikimedia's thumbnail hosts, without the query
     * Wikimedia adds (utm_source names the wiki asked: nothing the image needs). Null when it is not one.
     */
    private function thumbnail(string $url): ?string
    {
        $parts = parse_url($url);
        $path = $parts['path'] ?? '';

        return 'https' === ($parts['scheme'] ?? null) && \in_array($parts['host'] ?? null, self::THUMBNAIL_HOSTS, true) && '' !== $path
            ? 'https://'.$parts['host'].$path
            : null;
    }

    /** A file's page as the credits link to it: https on a Wikimedia or Wikipedia host only, else null. */
    private function descriptionPage(string $url): ?string
    {
        $parts = parse_url($url);
        $host = $parts['host'] ?? '';

        return 'https' === ($parts['scheme'] ?? null) && 1 === preg_match('/(?:^|\.)wiki(?:media|pedia)\.org$/', $host) ? $url : null;
    }

    /** A file's name as the APIs agree on it: spaces for underscores. */
    private function name(string $name): string
    {
        return str_replace('_', ' ', $name);
    }

    /**
     * A file's name from its page title ("Fichier:Paris: vue.jpg" is "Paris: vue.jpg"): a namespace holds no colon, a
     * name may.
     */
    private function withoutNamespace(string $title): string
    {
        $colon = strpos($title, ':');

        return $this->name(false === $colon ? $title : substr($title, $colon + 1));
    }
}
