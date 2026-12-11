<?php

declare(strict_types=1);

namespace App\Tests\Image;

use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Wikipedia's and Wikidata's APIs as App\Wikipedia\WikipediaArticles and App\Image\WikipediaImages call them, answered from synthetic data in the shapes
 * the real ones give (format version 2, file titles in the wiki's language, thumbnails at
 * thumb.wikimedia.org with Wikimedia's query). A MockHttpClient callback, also used by App\Tests\MockOllama.
 */
final class FakeWikimedia
{
    /** @var list<string> the URLs asked, in order */
    public array $requests = [];

    /** Every request fails as if Wikimedia could not be reached. */
    public bool $down = false;

    /** The next requests refused with a 429, as Wikimedia sends them, then answered again. */
    public int $refusals = 0;

    /** The Retry-After of those 429, if any. */
    public ?string $retryAfter = null;

    /** @var (\Closure(string): void)|null called with each URL asked, before it is answered */
    public ?\Closure $onRequest = null;

    /** Where the thumbnails are said to be. */
    public string $thumbnailHost = 'thumb.wikimedia.org';

    /** Where the files' pages are said to be. */
    public string $descriptionHost = 'commons.wikimedia.org';

    /**
     * @param array<string, array<string, array{lead?: string, item?: string, disambiguation?: bool, images?: list<string>, ns?: int, text?: string}>> $articles by language, then title
     * @param array<string, array<string, string>>                                                                                                     $search   by language, then search: the title found
     * @param array<string, list<string>>                                                                                                              $items    P18 of a Wikidata item
     * @param array<string, array{mime: string, width: int, license: string, short: string, artist: ?string, assessments: string}>                     $files    by name (self::photo())
     */
    public function __construct(
        public array $articles = [],
        public array $search = [],
        public array $items = [],
        public array $files = [],
    ) {
    }

    /**
     * A photo's metadata, free and large enough unless told otherwise.
     *
     * @return array{mime: string, width: int, license: string, short: string, artist: ?string, assessments: string}
     */
    public static function photo(string $license = 'cc-by-sa-4.0', string $short = 'CC BY-SA 4.0', ?string $artist = '<a href="//commons.wikimedia.org/wiki/User:Example">Jane &amp; Co</a>', string $assessments = '', string $mime = 'image/jpeg', int $width = 3000): array
    {
        return ['mime' => $mime, 'width' => $width, 'license' => $license, 'short' => $short, 'artist' => $artist, 'assessments' => $assessments];
    }

    /** Whether a URL is one of Wikimedia's APIs. */
    public static function serves(string $url): bool
    {
        return 1 === preg_match('#^https://([a-z]{2,3}\.wikipedia\.org|www\.wikidata\.org)/#', $url);
    }

    /**
     * @param array<string, mixed> $options
     */
    public function __invoke(string $method, string $url, array $options = []): ResponseInterface
    {
        $this->requests[] = $url;
        if ($this->onRequest instanceof \Closure) {
            ($this->onRequest)($url);
        }
        if ($this->down) {
            return new MockResponse('', ['error' => 'Could not resolve host']);
        }
        if ($this->refusals > 0) {
            --$this->refusals;

            return new MockResponse('Too many requests', ['http_code' => 429, 'response_headers' => null === $this->retryAfter ? [] : ['retry-after' => $this->retryAfter]]);
        }
        parse_str((string) parse_url($url, \PHP_URL_QUERY), $query);
        $parameter = static fn (string $name): string => \is_string($query[$name] ?? null) ? $query[$name] : '';
        $host = (string) parse_url($url, \PHP_URL_HOST);

        if ('www.wikidata.org' === $host) {
            $claims = array_map(static fn (string $name): array => ['mainsnak' => ['snaktype' => 'value', 'property' => 'P18', 'datavalue' => ['value' => $name, 'type' => 'string']]], $this->items[$parameter('entity')] ?? []);

            return $this->json(['claims' => [] === $claims ? [] : ['P18' => $claims]]);
        }

        $language = explode('.', $host)[0];
        $titles = $parameter('titles');
        if ('imageinfo' === $parameter('prop')) {
            return $this->json(['query' => ['pages' => array_map(fn (string $title): array => $this->file($language, $title), explode('|', $titles))]]);
        }
        if ('images' === $parameter('prop')) {
            $article = $this->articles[$language][$titles] ?? null;

            return $this->json(['query' => ['pages' => [['ns' => 0, 'title' => $titles, 'images' => array_map(
                static fn (string $name): array => ['ns' => 6, 'title' => self::namespace($language).':'.$name],
                $article['images'] ?? [],
            )]]]]);
        }
        if ('extracts|info' === $parameter('prop')) {
            $article = $this->articles[$language][$titles] ?? null;

            return $this->json(['query' => ['pages' => [null === $article ? ['ns' => 0, 'title' => $titles, 'missing' => true] : [
                'pageid' => 1, 'ns' => 0, 'title' => $titles,
                'fullurl' => 'https://'.$language.'.wikipedia.org/wiki/'.str_replace(' ', '_', $titles),
                'extract' => $article['text'] ?? '',
            ]]]]);
        }
        if ('search' === $parameter('generator')) {
            $title = $this->search[$language][$parameter('gsrsearch')] ?? null;

            return $this->json(null === $title ? ['batchcomplete' => true] : ['query' => ['pages' => [$this->article($language, $title) + ['index' => 1]]]]);
        }

        return $this->json(['query' => ['pages' => [$this->article($language, $titles)]]]);
    }

    /**
     * @return array<string, mixed>
     */
    private function article(string $language, string $title): array
    {
        $article = $this->articles[$language][$title] ?? null;
        if (null === $article) {
            return ['ns' => 0, 'title' => $title, 'missing' => true];
        }
        $props = [];
        if (isset($article['item'])) {
            $props['wikibase_item'] = $article['item'];
        }
        if ($article['disambiguation'] ?? false) {
            $props['disambiguation'] = '';
        }
        $page = ['pageid' => 1, 'ns' => $article['ns'] ?? 0, 'title' => $title];
        if (isset($article['lead'])) {
            $page['pageimage'] = str_replace(' ', '_', $article['lead']);
        }

        return $page + ([] === $props ? [] : ['pageprops' => $props]);
    }

    /**
     * @return array<string, mixed>
     */
    private function file(string $language, string $title): array
    {
        $name = str_replace('_', ' ', substr($title, (int) strpos($title, ':') + 1));
        $page = ['ns' => 6, 'title' => self::namespace($language).':'.$name, 'missing' => true, 'known' => true, 'imagerepository' => 'shared'];
        $file = $this->files[$name] ?? null;
        if (null === $file) {
            return ['ns' => 6, 'title' => self::namespace($language).':'.$name, 'missing' => true, 'imagerepository' => ''];
        }
        $path = str_replace(' ', '_', $name);
        $metadata = ['LicenseShortName' => $file['short'], 'License' => $file['license'], 'Assessments' => $file['assessments']];
        if (null !== $file['artist']) {
            $metadata['Artist'] = $file['artist'];
        }

        return $page + ['imageinfo' => [[
            'mime' => $file['mime'],
            'width' => $file['width'],
            'height' => intdiv($file['width'] * 3, 4),
            'thumburl' => 'https://'.$this->thumbnailHost.'/wikipedia/commons/thumb/a/a8/'.$path.'/960px-'.$path.'?utm_source='.$language.'.wikipedia.org&utm_campaign=imageinfo',
            'thumbwidth' => 960,
            'thumbheight' => 720,
            'descriptionurl' => 'https://'.$this->descriptionHost.'/wiki/File:'.$path,
            'extmetadata' => array_map(static fn (string $value): array => ['value' => $value, 'source' => 'commons-desc-page'], $metadata),
        ]]];
    }

    private static function namespace(string $language): string
    {
        return 'fr' === $language ? 'Fichier' : 'File';
    }

    /**
     * @param array<string, mixed> $data
     */
    private function json(array $data): MockResponse
    {
        return new MockResponse(json_encode($data, \JSON_THROW_ON_ERROR), ['response_headers' => ['content-type' => 'application/json']]);
    }
}
