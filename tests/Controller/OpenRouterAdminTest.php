<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Chat\TurnOutcome;
use App\Entity\ModelCall;
use App\Entity\TurnMetrics;
use App\Entity\User;
use App\Model\ModelCatalog;
use App\Tests\MockOllama;
use App\Tests\UsesConnectors;
use App\Twig\Components\OpenRouterCatalog;
use App\User\UserManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;
use Symfony\UX\LiveComponent\Test\TestLiveComponent;

/**
 * The "OpenRouter" admin page as the browser uses it: the page, then the OpenRouterCatalog Live Component.
 */
final class OpenRouterAdminTest extends WebTestCase
{
    use InteractsWithLiveComponents;
    use UsesConnectors;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        MockOllama::reset();
    }

    public function testOnlyAdminsReachTheOpenRouterPage(): void
    {
        $this->client->loginUser($this->user('paul@example.com'));
        $this->client->request('GET', '/admin/openrouter');

        self::assertResponseStatusCodeSame(403);
    }

    public function testTheModelsTheTerminalCanUseAreComparedOnOneTurn(): void
    {
        $this->client->loginUser($this->user('admin@example.com', admin: true));
        $crawler = $this->client->request('GET', '/admin/openrouter');

        self::assertResponseIsSuccessful();
        // Sorted by intelligence by default: the scored model first.
        self::assertSame(['qwen/qwen4-max', 'example/small-coder'], $crawler->filter('tbody tr > th small')->each(static fn ($cell): string => $cell->text()));
        // No tools: of no use to the terminal.
        self::assertSelectorTextNotContains('table', 'example/video-maker');
        // No turn recorded: the typical turn of app.turn_profile, 6,280 input tokens (16 % cached), 636 output.
        self::assertSelectorTextContains('#openrouter-estimates', 'a typical turn, 6,280 input tokens of which 16% read from the cache, 636 output tokens, 2.3 model calls');
        // 5,275.2 × 1.425 $ + 1,004.8 × 0.07125 $ + 636 × 4.275 $ per million = 0.0103 $, real × 1.296 = 0.0134 $.
        $qwen = $crawler->filter('#openrouter-qwen-qwen4-max > *')->each(static fn ($cell): string => $cell->text());
        self::assertSame(['43', '$0.01', '$0.013'], \array_slice($qwen, 1, 3));
        // 42.8 points ÷ 1.03 ¢; nothing cheaper is scored: best at its price.
        self::assertSame('42 ● best at its price', $qwen[4]);
        // Its only provider with tools (Alibaba): 2.26 calls × 0.9 s + 636 tokens at 60 per second.
        self::assertSame(['≈ 13 s', '60', '0.9 s', '262 k'], \array_slice($qwen, 5));
        // No cache price: cached tokens at the input price, 6,280 × 0.1 $ + 636 × 0.4 $ per million; no index.
        $coder = $crawler->filter('#openrouter-example-small-coder > *')->each(static fn ($cell): string => $cell->text());
        self::assertSame(['—', '$0.00088', '$0.0011', '—'], \array_slice($coder, 1, 4));
        self::assertSelectorTextContains('body', 'Real price = list price × 1.296');
        self::assertSelectorTextContains('body', '1–2 of 2');
        // Modern Web Guidance: a named table, its scrolling region reachable by the keyboard, the result announced once.
        self::assertSelectorTextContains('caption#openrouter-caption', 'OpenRouter models sorted by intelligence (descending), page 1 of 1');
        self::assertSame(['region', '0', 'openrouter-caption'], [$crawler->filter('.table-responsive')->attr('role'), $crawler->filter('.table-responsive')->attr('tabindex'), $crawler->filter('.table-responsive')->attr('aria-labelledby')]);
        self::assertSelectorTextContains('p[role="status"]', '2 models, sorted by intelligence (descending), page 1 of 1.');
        self::assertSelectorNotExists('nav .pagination', 'One page: no page links.');
        // "Refresh" stays after its action: the focus comes back to it (assets/live/focus.js).
        self::assertSame('openrouter-refresh', $crawler->filter('#openrouter-refresh[data-live-action-param="refresh"]')->attr('data-focus-after-render'));
    }

    public function testAModelsOwnTurnsGiveItsDurationAndCachedShareElseItsProviderEstimatesTheDuration(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        // 20 answered turns of Qwen4 Max, 72 % cached, 12 s each; failed and older turns do not count.
        foreach (range(1, 20) as $i) {
            $entityManager->persist(new TurnMetrics(new \DateTimeImmutable('-1 day'), 12_000, 'c1', 'qwen/qwen4-max', TurnOutcome::ANSWERED, 3, 2, [], 6_000, 500, 4_320));
        }
        $entityManager->persist(new TurnMetrics(new \DateTimeImmutable('-1 day'), 90_000, 'c1', 'qwen/qwen4-max', TurnOutcome::FAILED, 3, 2, [], 6_000, 500, 0));
        $entityManager->persist(new TurnMetrics(new \DateTimeImmutable('-40 days'), 90_000, 'c1', 'qwen/qwen4-max', TurnOutcome::ANSWERED, 3, 2, [], 6_000, 500, 0));
        $entityManager->flush();
        $endpoints = MockOllama::OPEN_ROUTER_ENDPOINTS;
        $endpoints['example/small-coder'][0]['latency_last_30m'] = ['p50' => 500];
        $endpoints['example/small-coder'][0]['throughput_last_30m'] = ['p50' => 100];
        MockOllama::$openRouterEndpoints = $endpoints;

        $crawler = $this->catalogAsAdmin()->render()->crawler();

        // 21 turns: fewer than 50, the typical turn stays app.turn_profile's.
        self::assertStringContainsString('a typical turn', $crawler->filter('#openrouter-estimates')->text());
        // Its own cached share: 1,758.4 × 1.425 $ + 4,521.6 × 0.07125 $ + 636 × 4.275 $ per million = 0.0055 $.
        $qwen = $crawler->filter('#openrouter-qwen-qwen4-max > *')->each(static fn ($cell): string => $cell->text());
        self::assertSame(['$0.0055', '12 s'], [$qwen[2], $qwen[5]]);
        // 2.26 calls × 0.5 s + 636 tokens at 100 per second.
        $coder = $crawler->filter('#openrouter-example-small-coder > *')->each(static fn ($cell): string => $cell->text());
        self::assertSame(['≈ 7 s', '100', '0.5 s'], \array_slice($coder, 5, 3));
    }

    public function testBestAtItsPriceAndIntelligencePerCent(): void
    {
        $this->useModels([
            $this->model('example/cheap', 30, '0.0000001'),
            $this->model('example/dearer-and-worse', 20, '0.000001'),
            $this->model('example/dearest-and-best', 50, '0.00001'),
        ]);
        $catalog = $this->catalogAsAdmin();

        $best = $catalog->render()->crawler()->filter('tbody tr')->each(static fn ($row): array => [$row->filter('small')->text(), str_contains($row->text(), 'best at its price')]);
        self::assertSame([['example/dearest-and-best', true], ['example/cheap', true], ['example/dearer-and-worse', false]], $best);

        $catalog->call('sortBy', ['column' => 'value']);
        self::assertSame(['example/cheap', 'example/dearer-and-worse', 'example/dearest-and-best'], $this->listedIds($catalog));
        $catalog->call('sortBy', ['column' => 'cost']);
        self::assertSame(['example/cheap', 'example/dearer-and-worse', 'example/dearest-and-best'], $this->listedIds($catalog));
    }

    public function testAColumnHeaderSortsTheListAndAgainTheOtherWay(): void
    {
        $unscored = $this->model('example/c-unscored', 0, '0.000001');
        unset($unscored['benchmarks']);
        $this->useModels([$this->model('example/b-cheap', 30, '0.0000001'), $this->model('example/a-dear', 50, '0.00001'), $unscored]);
        $catalog = $this->catalogAsAdmin();

        // Intelligence first, from the best; the unscored model last.
        $crawler = $catalog->render()->crawler();
        self::assertSame(['example/a-dear', 'example/b-cheap', 'example/c-unscored'], $this->listedIds($catalog));
        self::assertSame(['descending'], $crawler->filter('thead th[aria-sort]')->each(static fn ($th): string => (string) $th->attr('aria-sort')));
        self::assertSame('Intel.', $crawler->filter('thead th[aria-sort] button')->text());

        // Pressed again: the other way, the unscored model still last.
        $crawler = $catalog->call('sortBy', ['column' => 'intelligence'])->render()->crawler();
        self::assertSame(['example/b-cheap', 'example/a-dear', 'example/c-unscored'], $this->listedIds($catalog));
        self::assertSame('ascending', $crawler->filter('thead th[aria-sort]')->attr('aria-sort'));
        self::assertStringContainsString('sorted by intelligence (ascending)', $crawler->filter('p[role="status"]')->text());

        // Another column starts in its own direction: names A to Z, then Z to A.
        $catalog->call('sortBy', ['column' => 'name']);
        self::assertSame(['example/a-dear', 'example/b-cheap', 'example/c-unscored'], $this->listedIds($catalog));
        $catalog->call('sortBy', ['column' => 'name']);
        self::assertSame(['example/c-unscored', 'example/b-cheap', 'example/a-dear'], $this->listedIds($catalog));

        // Not a sorted column (a forged call, or "Real", which sorts as the cost): nothing changes.
        $catalog->call('sortBy', ['column' => 'real']);
        self::assertSame(['example/c-unscored', 'example/b-cheap', 'example/a-dear'], $this->listedIds($catalog));
        // Every column but "Real" has a sort button.
        self::assertCount(8, $catalog->render()->crawler()->filter('thead button[data-live-action-param="sortBy"]'));
    }

    public function testTheListSortsBySpeed(): void
    {
        MockOllama::$openRouterModels = [$this->model('example/slow', 30, '0.000001'), $this->model('example/fast', 20, '0.000001'), $this->model('example/unmeasured', 50, '0.000001')];
        MockOllama::$openRouterEndpoints = [
            // 2.26 calls × 1 s + 636 tokens at 50 per second: 15 s; 2.26 × 0.2 s + 636 at 300 per second: 3 s.
            'example/slow' => [$this->endpoint('slow', 1.0, latency: 1000, throughput: 50)],
            'example/fast' => [$this->endpoint('fast', 1.0, latency: 200, throughput: 300)],
            // No statistics: set aside by the default filters, no speed, last whatever the direction.
            'example/unmeasured' => [$this->endpoint('unmeasured', 1.0, latency: null)],
        ];
        $catalog = $this->catalogAsAdmin();

        $catalog->call('sortBy', ['column' => 'duration']);
        self::assertSame(['example/fast', 'example/slow', 'example/unmeasured'], $this->listedIds($catalog));
        self::assertStringContainsString('sorted by turn duration (ascending)', $catalog->render()->crawler()->filter('p[role="status"]')->text());
        $catalog->call('sortBy', ['column' => 'duration']);
        self::assertSame(['example/slow', 'example/fast', 'example/unmeasured'], $this->listedIds($catalog));
        $catalog->call('sortBy', ['column' => 'throughput']);
        self::assertSame(['example/fast', 'example/slow', 'example/unmeasured'], $this->listedIds($catalog));
        $catalog->call('sortBy', ['column' => 'latency']);
        self::assertSame(['example/fast', 'example/slow', 'example/unmeasured'], $this->listedIds($catalog));
        self::assertSame('ascending', $catalog->render()->crawler()->filter('#openrouter-sort-latency')->closest('th')?->attr('aria-sort'));
    }

    public function testTheProvidersOfAModelSortByTheirHeaders(): void
    {
        $catalog = $this->catalogAsAdmin();
        $catalog->call('toggle', ['id' => 'qwen/qwen4-max']);

        // Cheapest input first by default.
        self::assertSame(['Alibaba', 'Example Cloud'], $this->providers($catalog));
        // Throughput: fastest first, then the other way.
        $catalog->call('sortProvidersBy', ['column' => 'throughput']);
        self::assertSame(['Alibaba', 'Example Cloud'], $this->providers($catalog));
        $crawler = $catalog->call('sortProvidersBy', ['column' => 'throughput'])->render()->crawler();
        self::assertSame(['Example Cloud', 'Alibaba'], $this->providers($catalog));
        self::assertSame('ascending', $crawler->filter('#openrouter-qwen-qwen4-max-providers th[aria-sort]')->attr('aria-sort'));
        // Without statistics, a provider is last whatever the direction.
        $endpoints = MockOllama::OPEN_ROUTER_ENDPOINTS;
        $endpoints['qwen/qwen4-max'][1]['throughput_last_30m'] = null;
        MockOllama::$openRouterEndpoints = $endpoints;
        self::getContainer()->get('openrouter.cache')->clear();
        self::assertSame(['Example Cloud', 'Alibaba'], $this->providers($catalog));
        $catalog->call('sortProvidersBy', ['column' => 'throughput']);
        self::assertSame(['Example Cloud', 'Alibaba'], $this->providers($catalog));
        // Input price, dearest first on a second press.
        $catalog->call('sortProvidersBy', ['column' => 'input']);
        $catalog->call('sortProvidersBy', ['column' => 'input']);
        self::assertSame(['Example Cloud', 'Alibaba'], $this->providers($catalog));
    }

    public function testATurnIsTheAverageOfTheProvidersTheFiltersKeep(): void
    {
        MockOllama::$openRouterModels = [$this->model('example/spread', 40, '0.000001')];
        MockOllama::$openRouterEndpoints = ['example/spread' => [
            $this->endpoint('quantized', 0.1, quantization: 'fp4'),
            $this->endpoint('kept-a', 1.0, quantization: 'fp8', uptime: 99.5),
            $this->endpoint('kept-b', 2.0),
            $this->endpoint('kept-b/fast', 4.0, latency: 200, throughput: 300),
            $this->endpoint('rarely-up', 1.5, uptime: 97),
            $this->endpoint('unmeasured', 1.5, latency: null),
            $this->endpoint('slow', 1.5, latency: 5000, throughput: 20),
            $this->endpoint('no-tools', 0.05, tools: false),
        ]];
        $catalog = $this->catalogAsAdmin();

        // Defaults (app.provider_filter): 8 bits, 99 % up, 25 s a turn, no fast or priority tier. Kept: A and B,
        // 6,280 × 1 $ + 636 × 4 $ per million = 0.0088 $ and twice that: 0.0132 $ on average; 40 ÷ 1.32 ¢ = 30.
        self::assertSame(['$0.013', '$0.017', '30 ● best at its price'], $this->turnOf($catalog));
        self::assertSame(['8', '99', '25', null], [
            $catalog->render()->crawler()->filter('input[name="minimumBits"][checked]')->attr('value'),
            $catalog->render()->crawler()->filter('#openrouter-uptime')->attr('value'),
            $catalog->render()->crawler()->filter('#openrouter-seconds')->attr('value'),
            $catalog->render()->crawler()->filter('#openrouter-premium')->attr('checked'),
        ]);

        // Each provider says why it is set aside, its turn and its intelligence per cent.
        $crawler = $catalog->call('toggle', ['id' => 'example/spread'])->render()->crawler();
        self::assertStringContainsString('2 of 7 providers with tools meet the filters', $crawler->filter('#openrouter-example-spread-providers')->text());
        $reasons = [];
        foreach ($crawler->filter('#openrouter-example-spread-providers tbody tr') as $tr) {
            $cells = new Crawler($tr)->filter('td');
            $reasons[$cells->eq(0)->filter('small')->first()->text()] = [$cells->eq(0)->filter('.text-warning-emphasis')->count() > 0 ? $cells->eq(0)->filter('.text-warning-emphasis')->text() : null, $cells->eq(6)->text(), $cells->eq(7)->text()];
        }
        self::assertSame([
            'no-tools' => ['Set aside: no tools', '$0.00044', '907'],
            'quantized' => ['Set aside: under 8 bits', '$0.00088', '453'],
            'kept-a' => [null, '$0.0088', '45'],
            'rarely-up' => ['Set aside: up less than 99 %', '$0.013', '30'],
            // Same turn: by name. 2.26 calls × 5 s + 636 tokens at 20 per second.
            'slow' => ['Set aside: a turn ≈ 43 s, over 25 s', '$0.013', '30'],
            'unmeasured' => ['Set aside: no statistics', '$0.013', '30'],
            'kept-b' => [null, '$0.018', '23'],
            'kept-b/fast' => ['Set aside: fast or priority tier', '$0.035', '11'],
        ], $reasons);

        // Any precision: the fp4 provider joins, (0.00088 + 0.0088 + 0.0176) ÷ 3 = 0.0091 $.
        $catalog->set('minimumBits', 0);
        self::assertSame('$0.0091', $this->turnOf($catalog)[0]);
        // A value the page does not offer counts as "any"; back to the defaults.
        $catalog->set('minimumBits', 3);
        self::assertSame('$0.0091', $this->turnOf($catalog)[0]);
        $catalog->call('resetFilters');
        self::assertSame('$0.013', $this->turnOf($catalog)[0]);

        // Every limit off but the tools: the seven providers with tools.
        $catalog->set('minimumBits', 0);
        $catalog->set('minimumUptime', 0);
        $catalog->set('maximumSeconds', 0);
        $catalog->set('premiumTiers', true);
        self::assertStringContainsString('7 of 7 providers', $catalog->render()->crawler()->filter('#openrouter-example-spread-providers')->text());

        // Nothing kept: no cost, and out of "best at its price".
        $catalog->call('resetFilters');
        $catalog->set('maximumSeconds', 1);
        self::assertSame(['— no provider meets the filters', '—', '—'], $this->turnOf($catalog));
    }

    public function testTheFiltersComeFromTheUrl(): void
    {
        $this->client->loginUser($this->user('admin@example.com', admin: true));
        MockOllama::$openRouterModels = [$this->model('example/spread', 40, '0.000001')];
        MockOllama::$openRouterEndpoints = ['example/spread' => [$this->endpoint('quantized', 0.1, quantization: 'fp4')]];

        $crawler = $this->client->request('GET', '/admin/openrouter');
        // Said to assistive technologies; the note under the filters explains "—" to everyone.
        self::assertSame('— no provider meets the filters', $crawler->filter('#openrouter-example-spread > *')->eq(2)->text());

        $crawler = $this->client->request('GET', '/admin/openrouter?minimumBits=0');
        self::assertSame('$0.00088', $crawler->filter('#openrouter-example-spread > *')->eq(2)->text());
        self::assertSame('0', $crawler->filter('input[name="minimumBits"][checked]')->attr('value'));
    }

    public function testTheListIsShownByPagesOf15(): void
    {
        $this->useModels(array_map(fn (int $i): array => $this->model(\sprintf('example/model-%02d', $i), 100 - $i, '0.000001'), range(1, 60)));
        $catalog = $this->catalogAsAdmin();

        $crawler = $catalog->render()->crawler();
        self::assertCount(OpenRouterCatalog::PER_PAGE, $crawler->filter('tbody tr'));
        self::assertStringContainsString('1–15 of 60', $crawler->text());
        self::assertSame(['Previous', '1', '2', '…', '4', 'Next'], $crawler->filter('.pagination .page-link')->each(static fn ($link): string => $link->text()));
        self::assertSame('page', $crawler->filter('.pagination .active .page-link')->attr('aria-current'));

        $crawler = $catalog->call('goTo', ['page' => 4])->render()->crawler();
        self::assertSame(['example/model-46', 'example/model-60'], [$this->listedIds($catalog)[0], $this->listedIds($catalog)[14]]);
        self::assertStringContainsString('46–60 of 60', $crawler->text());
        self::assertNotNull($crawler->filter('.pagination .page-link')->last()->attr('disabled'), 'No page after the last.');

        self::assertStringContainsString('60 models, sorted by intelligence (descending), page 4 of 4.', $crawler->filter('p[role="status"]')->text());
        // A search starts again from the first page.
        $catalog->set('query', 'model-0');
        $component = $catalog->component();
        self::assertInstanceOf(OpenRouterCatalog::class, $component);
        self::assertSame(1, $component->page);
        self::assertCount(9, $this->listedIds($catalog));

        // A page out of range (an old link) shows the nearest one.
        $catalog->call('goTo', ['page' => 99]);
        self::assertStringContainsString('1–9 of 9', $catalog->render()->crawler()->text());
    }

    public function testSearchAndSortChangeTheList(): void
    {
        $catalog = $this->catalogAsAdmin();

        $catalog->call('sortBy', ['column' => 'cost']);
        self::assertSame(['example/small-coder', 'qwen/qwen4-max'], $this->listedIds($catalog));

        $catalog->set('query', 'QWEN');
        self::assertSame(['qwen/qwen4-max'], $this->listedIds($catalog));
    }

    public function testOpeningAModelShowsItsProviders(): void
    {
        $catalog = $this->catalogAsAdmin();

        $crawler = $catalog->call('toggle', ['id' => 'qwen/qwen4-max'])->render()->crawler();
        $html = $crawler->html();

        // The model's name is the button; it says the providers' row is open, and which.
        $button = $crawler->filter('#openrouter-qwen-qwen4-max button[data-live-action-param="toggle"]');
        self::assertSame(['true', 'openrouter-qwen-qwen4-max-providers'], [$button->attr('aria-expanded'), $button->attr('aria-controls')]);
        self::assertStringContainsString('Example Cloud', $html);
        self::assertStringContainsString('fp8', $html);
        self::assertStringContainsString('812 ms', $html);
        self::assertStringContainsString('42 tok/s', $html);
        // Prices per million tokens, list and real: 1.425 $ × (1 + 8 %) × (1 + 20 %) = 1.8468 $.
        self::assertStringContainsString('$1.425', $crawler->filter('#openrouter-qwen-qwen4-max-providers')->text());
        self::assertStringContainsString('real $1.847', $crawler->filter('#openrouter-qwen-qwen4-max-providers')->text());

        self::assertStringNotContainsString('Example Cloud', $catalog->call('toggle', ['id' => 'qwen/qwen4-max'])->render()->toString(), 'A second click folds it.');
    }

    public function testAnAdminChoosesAProviderForAConnector(): void
    {
        $connector = self::openRouter('qwen/qwen4-max', ['alibaba']);
        $other = self::openRouter('qwen/qwen4-max', ['alibaba']);
        $catalog = $this->catalogAsAdmin($connector);
        $html = $catalog->render()->toString();
        self::assertStringContainsString('Connector #'.$connector.':', $html);
        self::assertStringContainsString('model qwen/qwen4-max, provider: alibaba.', $html);

        $catalog->call('toggle', ['id' => 'qwen/qwen4-max']);
        // Alibaba is this connector's, Example Cloud does not serve this model with tools: nothing to choose.
        $crawler = $catalog->render()->crawler();
        self::assertCount(0, $crawler->filter('button[data-live-action-param="choose"]'));
        self::assertCount(2, $crawler->filter('.badge:contains("in use")'), 'The model row and its provider.');

        $catalog->call('toggle', ['id' => 'example/small-coder']);
        $html = $catalog->call('choose', ['id' => 'example/small-coder', 'provider' => 'example-cloud'])->render()->toString();

        self::assertStringContainsString('Done: this connector&#039;s conversations use this model and provider', $html);
        // In a live region already on the page; the search has a visible label; a provider's
        // buttons say which provider; "tools" in words.
        $crawler = $catalog->render()->crawler();
        self::assertStringContainsString('Done', $crawler->filter('[role="status"] > .alert-success')->text());
        self::assertSame('Search a model', $crawler->filter('label[for="openrouter-search"]')->text());
        $evaluate = $crawler->filter('a[href*="provider=example-cloud"]');
        self::assertStringContainsString('Example Cloud', $crawler->filter('#'.$evaluate->attr('aria-describedby'))->text());
        $tools = $crawler->filter('td.text-center > .visually-hidden')->each(static fn ($cell): string => $cell->text());
        self::assertNotEmpty($tools);
        self::assertSame([], array_diff($tools, ['Yes', 'No']));
        self::assertStringContainsString('Chosen by admin@example.com', $html);
        $models = self::getContainer()->get(ModelCatalog::class);
        self::assertSame(['example/small-coder', ['example-cloud']], [$models->modelOf($connector), $models->providersOf($connector)]);
        self::assertSame('qwen/qwen4-max', $models->modelOf($other), 'Only the connector being set up.');
    }

    public function testBrowsingWithoutAConnectorOffersNoChoice(): void
    {
        $paid = self::openRouter();
        $catalog = $this->catalogAsAdmin();

        $crawler = $catalog->call('toggle', ['id' => 'example/small-coder'])->render()->crawler();

        self::assertStringContainsString('go through the section Connectors', $crawler->text());
        self::assertCount(0, $crawler->filter('button[data-live-action-param="choose"]'));
        self::assertCount(1, $crawler->filter('a[href="/admin/evals/new?connector='.$paid.'&model=example/small-coder&provider=example-cloud"]'), 'Evaluated through the first OpenRouter connector.');
    }

    public function testAChoiceWithoutAConnectorIsRefused(): void
    {
        $catalog = $this->catalogAsAdmin();
        $this->client->catchExceptions(true);

        $catalog->call('choose', ['id' => 'example/small-coder', 'provider' => 'example-cloud']);

        self::assertResponseStatusCodeSame(404);
    }

    public function testAForgedChoiceIsRefused(): void
    {
        $connector = self::openRouter();
        $catalog = $this->catalogAsAdmin($connector);

        $html = $catalog->call('choose', ['id' => 'qwen/qwen4-max', 'provider' => 'example-cloud'])->render()->toString();

        self::assertStringContainsString('Not changed', $html);
        self::assertSame(['alibaba'], self::getContainer()->get(ModelCatalog::class)->providersOf($connector));
    }

    public function testALocalConnectorIsNotSetUpHere(): void
    {
        $catalog = $this->catalogAsAdmin(self::ollama());

        self::assertStringContainsString('go through the section Connectors', $catalog->render()->toString());
    }

    public function testTheMonthsSpendIsShownAndBatchVariantsAreNotOffered(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist(new ModelCall(new \DateTimeImmutable(), 'qwen/qwen4-max', 0.0042));
        $entityManager->persist(new ModelCall(new \DateTimeImmutable('-2 months'), 'qwen/qwen4-max', 1.5));
        $entityManager->flush();
        $this->client->loginUser($this->user('admin@example.com', admin: true));

        $crawler = $this->client->request('GET', '/admin/openrouter');

        self::assertMatchesRegularExpression('/Recorded by Ernest this month: \$\s?0\.0042 \(real \$\s?0\.0054\), 1 call/u', $crawler->filter('body')->text());
        // The test environment's fake key: the balance MockOllama answers.
        self::assertSelectorTextContains('body', '$9.60 of credits left');
        self::assertSelectorTextNotContains('table', 'example/small-coder:batch');
    }

    public function testWhenOpenRouterDoesNotAnswerThePageSaysSo(): void
    {
        MockOllama::$openRouterModels = null;
        $this->client->loginUser($this->user('admin@example.com', admin: true));
        $this->client->request('GET', '/admin/openrouter');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.alert-danger', 'unavailable');
    }

    public function testANonAdminCannotReplayTheComponent(): void
    {
        $catalog = $this->catalogAsAdmin();
        $this->client->loginUser($this->user('paul@example.com'));
        $this->client->catchExceptions(true);

        $catalog->call('refresh');

        self::assertResponseStatusCodeSame(403);
    }

    private function catalogAsAdmin(?string $connector = null): TestLiveComponent
    {
        $this->client->loginUser($this->user('admin@example.com', admin: true));
        $catalog = $this->createLiveComponent('OpenRouterCatalog', null === $connector ? [] : ['connector' => $connector], $this->client);
        $catalog->render();

        return $catalog;
    }

    /**
     * @return list<string>
     */
    private function listedIds(TestLiveComponent $catalog): array
    {
        return $catalog->render()->crawler()->filter('tbody tr > th small')->each(static fn ($cell): string => $cell->text());
    }

    /**
     * A catalogue model the terminal can use: tools, text out, no cache price, output at four times the input price.
     *
     * @return array{id: string, name: string, created: int, context_length: int, architecture: array<string, list<string>>, pricing: array{prompt: string, completion: string}, supported_parameters: list<string>, benchmarks?: array<string, array<string, float>>}
     */
    private function model(string $id, float $intelligence, string $inputPrice): array
    {
        return [
            'id' => $id, 'name' => $id, 'created' => 1795000000, 'context_length' => 32768,
            'architecture' => ['input_modalities' => ['text'], 'output_modalities' => ['text']],
            'pricing' => ['prompt' => $inputPrice, 'completion' => (string) ((float) $inputPrice * 4)],
            'supported_parameters' => ['tools'],
            'benchmarks' => ['artificial_analysis' => ['intelligence_index' => $intelligence]],
        ];
    }

    /**
     * Cost, real cost and intelligence per cent of a turn of example/spread.
     *
     * @return list<string>
     */
    private function turnOf(TestLiveComponent $catalog): array
    {
        return \array_slice($catalog->render()->crawler()->filter('#openrouter-example-spread > *')->each(static fn ($cell): string => $cell->text()), 2, 3);
    }

    /**
     * These models as the catalogue, each at one provider the filters keep, at the model's price.
     *
     * @param list<array{id: string, pricing: array{prompt: string, completion: string}}> $models
     */
    private function useModels(array $models): void
    {
        MockOllama::$openRouterModels = $models;
        MockOllama::$openRouterEndpoints = [];
        foreach ($models as $model) {
            MockOllama::$openRouterEndpoints[$model['id']] = [$this->endpoint('example-cloud', (float) $model['pricing']['prompt'] * 1e6)];
        }
    }

    /**
     * A provider of the test model with tools, its prices per million tokens (output at four times the input), no
     * cache price; by default unknown precision, always up, 0.5 s to the first token and 100 tokens per second (a turn
     * of about 7 s).
     *
     * @return array<string, mixed>
     */
    private function endpoint(string $tag, float $inputPerMillion, string $quantization = 'unknown', float $uptime = 100, ?float $latency = 500, float $throughput = 100, bool $tools = true): array
    {
        return [
            'provider_name' => $tag, 'tag' => $tag, 'quantization' => $quantization, 'context_length' => 32768,
            'pricing' => ['prompt' => \sprintf('%.10F', $inputPerMillion / 1e6), 'completion' => \sprintf('%.10F', 4 * $inputPerMillion / 1e6)],
            'uptime_last_1d' => $uptime,
            'latency_last_30m' => null === $latency ? null : ['p50' => $latency], 'throughput_last_30m' => null === $latency ? null : ['p50' => $throughput],
            'supported_parameters' => $tools ? ['tools'] : [],
        ];
    }

    /**
     * @return list<string>
     */
    private function providers(TestLiveComponent $catalog): array
    {
        // The name alone: without its tag nor why the filters set it aside.
        return $catalog->render()->crawler()->filter('[id$="-providers"] tbody tr td:first-child')->each(static fn ($cell): string => trim(str_replace($cell->filter('small')->each(static fn ($small): string => $small->text()), '', $cell->text())));
    }

    private function user(string $email, bool $admin = false): User
    {
        $user = new User();
        $user->setEmail($email);
        $user->setAdmin($admin);
        $users = self::getContainer()->get(UserManager::class);
        $users->changePassword($user, 'un-mot-de-passe-solide');
        $users->save($user);

        return $user;
    }
}
