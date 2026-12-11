<?php

declare(strict_types=1);

namespace App\Wikipedia;

use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The article of a Wikipedia a subject leads to, and that article's text. Shared by the photos of ```image blocks
 * (App\Image\WikipediaImages) and the model's `wikipedia` command (WikipediaCommand).
 *
 * A subject is first read as an article's exact title (redirects followed), else it is Wikipedia's first search result;
 * a disambiguation page and anything outside the articles (namespace 0: a user page, the sandbox) are never an article.
 * Requests go through wikimedia.client (User-Agent, Wikimedia's rate limit: App\Image\WikimediaRateLimitedClient).
 */
final readonly class WikipediaArticles
{
    public function __construct(
        #[Target('wikimedia.client')]
        private HttpClientInterface $wikimediaClient,
    ) {
    }

    /**
     * The wikis to look in for a reader: theirs, then English. A locale that is not a wiki's code is skipped.
     *
     * @return list<string>
     */
    public static function languages(string $locale): array
    {
        return array_values(array_filter(
            array_unique([$locale, 'en']),
            static fn (string $language): bool => 1 === preg_match('/^[a-z]{2,3}$/', $language),
        ));
    }

    /**
     * The article a subject leads to in one wiki, or null when there is none.
     *
     * @throws ExceptionInterface when Wikimedia cannot be reached or answers an error
     */
    public function find(string $language, string $subject): ?WikipediaArticle
    {
        // "|" would ask for several titles at once: only a search can take it.
        return (str_contains($subject, '|') ? null : $this->article($language, ['titles' => $subject, 'redirects' => 1]))
            // Not an article's exact title ("lions d'Afrique"), or a disambiguation page: Wikipedia's first result.
            ?? $this->article($language, ['generator' => 'search', 'gsrsearch' => $subject, 'gsrlimit' => 1, 'gsrnamespace' => 0]);
    }

    /**
     * An article's text without markup, its sections as "== Title ==" lines (TextExtracts), and its address; null when
     * the article has no text.
     *
     * @throws ExceptionInterface when Wikimedia cannot be reached or answers an error
     */
    public function text(WikipediaArticle $article): ?WikipediaText
    {
        $page = $this->pages($article->language, [
            'titles' => $article->title,
            'prop' => 'extracts|info',
            'explaintext' => 1,
            'exsectionformat' => 'wiki',
            'inprop' => 'url',
        ])[0] ?? null;
        $text = WikimediaJson::text($page, 'extract');
        $url = WikimediaJson::text($page, 'fullurl');
        if (null === $text || '' === trim($text) || null === $url || !str_starts_with($url, 'https://'.$article->language.'.wikipedia.org/')) {
            return null;
        }

        return new WikipediaText($article, $url, $text);
    }

    /**
     * The pages of a query to a Wikipedia's API (format version 2: pages as a list), in a generator's order.
     *
     * @param array<string, string|int> $query
     *
     * @return list<mixed>
     *
     * @throws ExceptionInterface when Wikimedia cannot be reached or answers an error
     */
    public function pages(string $language, array $query): array
    {
        $data = $this->wikimediaClient->request('GET', 'https://'.$language.'.wikipedia.org/w/api.php', [
            'query' => $query + ['action' => 'query', 'format' => 'json', 'formatversion' => 2],
        ])->toArray();
        $pages = WikimediaJson::at($data, 'query', 'pages');
        if (!\is_array($pages)) {
            return [];
        }
        // A generator gives its pages by id; "index" says their rank.
        usort($pages, static fn (mixed $a, mixed $b): int => WikimediaJson::at($a, 'index') <=> WikimediaJson::at($b, 'index'));

        return $pages;
    }

    /**
     * The article a query finds, or null when there is none (or a disambiguation page).
     *
     * @param array<string, string|int> $query
     *
     * @throws ExceptionInterface
     */
    private function article(string $language, array $query): ?WikipediaArticle
    {
        $page = $this->pages($language, $query + ['prop' => 'pageimages|pageprops', 'piprop' => 'name', 'pilicense' => 'free', 'ppprop' => 'disambiguation|wikibase_item'])[0] ?? null;
        $title = WikimediaJson::text($page, 'title');
        if (null === $title || 0 !== WikimediaJson::at($page, 'ns') || null !== WikimediaJson::at($page, 'missing')
            || null !== WikimediaJson::at($page, 'invalid') || null !== WikimediaJson::at($page, 'pageprops', 'disambiguation')) {
            return null;
        }
        $lead = WikimediaJson::text($page, 'pageimage');
        $item = WikimediaJson::text($page, 'pageprops', 'wikibase_item');

        return new WikipediaArticle(
            $language,
            $title,
            null === $lead ? null : str_replace('_', ' ', $lead),
            null !== $item && 1 === preg_match('/^Q\d+$/', $item) ? $item : null,
        );
    }
}
