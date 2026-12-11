<?php

declare(strict_types=1);

namespace App\Twig\Components;

use App\Entity\Connector;
use App\Entity\EvalSeries;
use App\Entity\User;
use App\Eval\SeriesScore;
use App\Eval\SeriesScores;
use App\Model\Connectors;
use App\Model\ConnectorType;
use App\OpenRouter\OpenRouterAccount;
use App\OpenRouter\OpenRouterBalance;
use App\OpenRouter\OpenRouterBilling;
use App\OpenRouter\OpenRouterEndpoint;
use App\OpenRouter\OpenRouterModel;
use App\OpenRouter\OpenRouterModelList;
use App\OpenRouter\ProviderFilter;
use App\OpenRouter\ProviderMeans;
use App\OpenRouter\TurnProfile;
use App\OpenRouter\TurnProfiles;
use App\Repository\ConnectorRepository;
use App\Repository\ModelCallRepository;
use App\Twig\Components\Table\SortedPages;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\DefaultActionTrait;

use function Symfony\Component\String\u;

/**
 * Admin page "OpenRouter": the models the terminal can use (they accept tools), PER_PAGE per page, compared on one turn
 * of the harness (TurnProfiles) averaged over the providers its filters keep (ProviderFilter): what it costs (list and
 * real price, OpenRouterBilling), the Artificial Analysis Intelligence Index per cent of it, "best at its price", how
 * long it lasts and its providers' speed; the providers of one model on demand, each of which can be chosen for the
 * OpenRouter connector being set up (reached from the section "Connectors"); the account's balance and what the harness
 * spent this month (ModelCall).
 *
 * Usage: <twig:OpenRouterCatalog /> (admin pages only; every Live request checks the role again).
 */
#[AsLiveComponent]
// Live requests go to /_components, outside the /admin access rule: each one runs the component as a controller.
#[IsGranted('ROLE_ADMIN')]
final class OpenRouterCatalog
{
    use DefaultActionTrait;
    use SortedPages;

    /**
     * Columns of the list its headers sort, with the direction a first press sorts in: "Real" sorts as the cost would.
     */
    public const array SORTS = [
        'name' => 'asc', 'intelligence' => 'desc', 'cost' => 'asc', 'value' => 'desc',
        'duration' => 'asc', 'throughput' => 'desc', 'latency' => 'asc', 'context' => 'desc',
    ];

    /** Columns of a model's providers, sorted the same way; cheapest input first by default. */
    public const array PROVIDER_SORTS = [
        'provider' => 'asc', 'quantization' => 'asc', 'context' => 'desc', 'input' => 'asc', 'output' => 'asc', 'cache' => 'asc', 'turn' => 'asc', 'value' => 'desc',
        'uptime' => 'desc', 'latency' => 'asc', 'throughput' => 'desc', 'tools' => 'desc',
    ];

    public const int PER_PAGE = 15;

    #[LiveProp(writable: true, onUpdated: 'firstPage', url: true)]
    public string $query = '';

    /** A key of SORTS, set by sortBy(); anything else (an old link) sorts as "intelligence". */
    #[LiveProp(url: true)]
    public string $sort = 'intelligence';

    /** "asc" or "desc"; anything else takes the column's own direction. */
    #[LiveProp(url: true)]
    public string $direction = 'desc';

    /** A key of PROVIDER_SORTS, set by sortProvidersBy(). */
    #[LiveProp]
    public string $providerSort = 'input';

    #[LiveProp]
    public string $providerDirection = 'asc';

    /** From 1; out of range shows the nearest page. */
    #[LiveProp(url: true)]
    public int $page = 1;

    /** Key of the OpenRouter connector whose model is being chosen; '' for none (browsing, evaluating). */
    #[LiveProp(url: true)]
    public string $connector = '';

    /** Model whose providers are shown; '' for none. */
    #[LiveProp(url: true)]
    public string $open = '';

    // The filters of the providers a turn is averaged over (ProviderFilter), set to app.provider_filter by mount();
    // 0 turns a limit off (an emptied field sends 0).
    #[LiveProp(writable: true, onUpdated: 'firstPage', url: true)]
    public int $minimumBits = 0;

    #[LiveProp(writable: true, onUpdated: 'firstPage', url: true)]
    public float $minimumUptime = 0.0;

    #[LiveProp(writable: true, onUpdated: 'firstPage', url: true)]
    public float $maximumSeconds = 0.0;

    #[LiveProp(writable: true, onUpdated: 'firstPage', url: true)]
    public bool $premiumTiers = false;

    /** The last refresh failed (this render only). */
    public bool $refreshFailed = false;

    /** Outcome of the last choice: "chosen" or "refused" (this render only). */
    public ?string $choice = null;

    /**
     * What a turn costs with each model, computed once per render (a component is not a shared service).
     *
     * @var array<string, array{profile: TurnProfile, means: ?ProviderMeans, cost: ?float, seconds: ?float, value: ?float, best: bool}>|null
     */
    private ?array $estimates = null;

    /** @var array{typical: TurnProfile, measured: bool, models: array<string, TurnProfile>}|null */
    private ?array $profiles = null;

    public function __construct(
        private readonly OpenRouterModelList $list,
        private readonly OpenRouterBilling $billing,
        private readonly ConnectorRepository $connectors,
        private readonly Connectors $actions,
        private readonly OpenRouterAccount $account,
        private readonly ModelCallRepository $calls,
        private readonly ClockInterface $clock,
        private readonly Security $security,
        private readonly SeriesScores $scores,
        private readonly TurnProfiles $turnProfiles,
        /** @var array{minimum_bits: int, minimum_uptime: float, maximum_seconds: float, premium_tiers: bool} */
        #[Autowire(param: 'app.provider_filter')]
        private readonly array $filterDefaults,
    ) {
    }

    /**
     * The filters start at their defaults; the URL's values come after (Live's PostMount).
     */
    public function mount(): void
    {
        $this->resetFilters();
    }

    #[LiveAction]
    public function resetFilters(): void
    {
        $this->minimumBits = $this->filterDefaults['minimum_bits'];
        $this->minimumUptime = $this->filterDefaults['minimum_uptime'];
        $this->maximumSeconds = $this->filterDefaults['maximum_seconds'];
        $this->premiumTiers = $this->filterDefaults['premium_tiers'];
        $this->firstPage();
    }

    /**
     * The filters as typed, kept within their bounds (a forged or emptied value turns a limit off, never fails).
     */
    public function getFilter(): ProviderFilter
    {
        return new ProviderFilter(
            \in_array($this->minimumBits, [8, 16], true) ? $this->minimumBits : 0,
            clamp($this->minimumUptime, 0.0, 100.0),
            max(0.0, $this->maximumSeconds),
            $this->premiumTiers,
        );
    }

    /**
     * A column header pressed: sorts by it in its own direction, or the other way when it already sorts the list.
     */
    #[LiveAction]
    public function sortBy(#[LiveArg] string $column): void
    {
        if (!isset(self::SORTS[$column])) {
            return;
        }
        $this->direction = $column === $this->getSort() ? $this->reverse($this->getDirection()) : self::SORTS[$column];
        $this->sort = $column;
        $this->firstPage();
    }

    #[LiveAction]
    public function sortProvidersBy(#[LiveArg] string $column): void
    {
        if (!isset(self::PROVIDER_SORTS[$column])) {
            return;
        }
        $this->providerDirection = $column === $this->getProviderSort() ? $this->reverse($this->getProviderDirection()) : self::PROVIDER_SORTS[$column];
        $this->providerSort = $column;
    }

    /** The column sorting the list: a key of SORTS. */
    public function getSort(): string
    {
        return isset(self::SORTS[$this->sort]) ? $this->sort : 'intelligence';
    }

    public function getDirection(): string
    {
        return \in_array($this->direction, ['asc', 'desc'], true) ? $this->direction : self::SORTS[$this->getSort()];
    }

    public function getProviderSort(): string
    {
        return isset(self::PROVIDER_SORTS[$this->providerSort]) ? $this->providerSort : 'input';
    }

    public function getProviderDirection(): string
    {
        return \in_array($this->providerDirection, ['asc', 'desc'], true) ? $this->providerDirection : self::PROVIDER_SORTS[$this->getProviderSort()];
    }

    /**
     * The latest finished eval series of each model that has one, with its global score (an evaluated model shows it
     * in the listing).
     *
     * @return array<string, array{series: EvalSeries, score: SeriesScore}> model id => latest finished series
     */
    public function getEvaluations(): array
    {
        return $this->scores->latestPerModel();
    }

    #[LiveAction]
    public function toggle(#[LiveArg] string $id): void
    {
        $this->open = $this->open === $id ? '' : $id;
    }

    /**
     * The connector being set up uses this provider of this model from its next model call, in every conversation.
     */
    #[LiveAction]
    public function choose(#[LiveArg] string $id, #[LiveArg] string $provider): void
    {
        $target = $this->getTarget();
        if (!$target instanceof Connector) {
            throw new NotFoundHttpException();
        }
        try {
            $this->actions->chooseOpenRouter($target, $id, $provider, $this->security->getUser()?->getUserIdentifier() ?? '');
            $this->choice = 'chosen';
        } catch (ExceptionInterface|\InvalidArgumentException) {
            $this->choice = 'refused';
        }
    }

    /**
     * The OpenRouter connector being set up; null when browsing (or a key that is not an OpenRouter connector's).
     */
    public function getTarget(): ?Connector
    {
        $connector = '' === $this->connector ? null : $this->connectors->findByKey($this->connector);

        return ConnectorType::OpenRouter === $connector?->getType() ? $connector : null;
    }

    /**
     * Models some OpenRouter connector uses now, with their providers.
     *
     * @return array<string, list<string>> model id => providers
     */
    public function getInUse(): array
    {
        $inUse = [];
        foreach ($this->connectors->ordered() as $connector) {
            $model = $connector->getModel();
            if (ConnectorType::OpenRouter === $connector->getType() && null !== $model) {
                $inUse[$model] = [...$inUse[$model] ?? [], ...$connector->getProviders()];
            }
        }

        return $inUse;
    }

    /**
     * The connector an evaluation runs through: the one being set up, else the first OpenRouter one; null: none.
     */
    public function getEvalConnector(): ?string
    {
        return $this->getTarget()?->getKey() ?? array_find(
            array_map(static fn (Connector $connector): ?string => ConnectorType::OpenRouter === $connector->getType() && null !== $connector->getModel() ? $connector->getKey() : null, $this->connectors->ordered()),
            static fn (?string $key): bool => null !== $key,
        );
    }

    public function getBalance(): ?OpenRouterBalance
    {
        return $this->account->balance();
    }

    /**
     * What the harness's model calls cost since the start of the month, in the admin's time zone.
     *
     * @return array{calls: int, tokens: int, cost: float}
     */
    public function getMonthSpend(): array
    {
        $user = $this->security->getUser();
        $timezone = new \DateTimeZone($user instanceof User ? $user->getTimezone() : 'UTC');

        return $this->calls->totalSince($this->clock->now()->setTimezone($timezone)->modify('first day of this month midnight'));
    }

    #[LiveAction]
    public function refresh(): void
    {
        $this->account->forget();
        try {
            $this->list->refresh();
        } catch (ExceptionInterface) {
            $this->refreshFailed = true;
        }
    }

    /**
     * @return list<OpenRouterModel>|null null: no catalogue (OpenRouter never answered)
     */
    public function getModels(): ?array
    {
        try {
            $all = $this->list->all();
        } catch (ExceptionInterface) {
            return null;
        }

        $query = trim($this->query);
        $models = array_values(array_filter(
            $all,
            static fn (OpenRouterModel $model): bool => $model->suitsTheTerminal()
                && ('' === $query || u($model->id.' '.$model->name)->ignoreCase()->containsAny($query)),
        ));
        usort($models, $this->comparator($this->estimatesOf($all)));

        return $models;
    }

    /**
     * What a turn costs with each model the terminal can use (the whole catalogue, whatever the search: "best at its
     * price" does not depend on it), by model id, averaged over the providers the filters keep. means: null when
     * OpenRouter did not give its providers; cost: one turn in US dollars (list price), null: no provider kept, or
     * variable; seconds: the model's own turns' when measured, else its providers' estimate; value: intelligence
     * points per cent of a turn, null: no index, free or no cost; best: no cheaper model has a better intelligence.
     *
     * @return array<string, array{profile: TurnProfile, means: ?ProviderMeans, cost: ?float, seconds: ?float, value: ?float, best: bool}>
     */
    public function getEstimates(): array
    {
        try {
            return $this->estimatesOf($this->list->all());
        } catch (ExceptionInterface) {
            return [];
        }
    }

    /**
     * The typical turn the estimates use, and whether it comes from the harness's own turns.
     *
     * @return array{typical: TurnProfile, measured: bool, models: array<string, TurnProfile>}
     */
    public function getProfiles(): array
    {
        if (null === $this->profiles) {
            try {
                $catalogue = array_keys($this->list->all());
            } catch (ExceptionInterface) {
                $catalogue = [];
            }
            $this->profiles = $this->turnProfiles->read($catalogue);
        }

        return $this->profiles;
    }

    /**
     * @param array<string, OpenRouterModel> $all
     *
     * @return array<string, array{profile: TurnProfile, means: ?ProviderMeans, cost: ?float, seconds: ?float, value: ?float, best: bool}>
     */
    private function estimatesOf(array $all): array
    {
        if (null !== $this->estimates) {
            return $this->estimates;
        }

        $profiles = $this->getProfiles();
        $profileOf = [];
        foreach ($all as $id => $model) {
            if ($model->suitsTheTerminal()) {
                $profileOf[$id] = $profiles['models'][$id] ?? $profiles['typical'];
            }
        }
        try {
            $endpoints = $this->list->endpointsOf(array_keys($profileOf));
        } catch (ExceptionInterface) {
            $endpoints = [];
        }
        $filter = $this->getFilter();
        $means = [];
        $costs = [];
        foreach ($profileOf as $id => $profile) {
            $means[$id] = isset($endpoints[$id]) ? $filter->means($endpoints[$id], $profile) : null;
            $costs[$id] = $all[$id]->pricing->isVariable() ? null : $means[$id]?->cost;
        }
        $best = $this->bestAtTheirPrice($all, array_filter($costs, static fn (?float $cost): bool => null !== $cost));

        $estimates = [];
        foreach ($profileOf as $id => $profile) {
            $cost = $costs[$id];
            $estimates[$id] = [
                'profile' => $profile,
                'means' => $means[$id],
                'cost' => $cost,
                'seconds' => $profile->measuredSeconds ?? $means[$id]?->seconds,
                'value' => self::value($all[$id]->intelligenceIndex, $cost),
                'best' => isset($best[$id]),
            ];
        }

        return $this->estimates = $estimates;
    }

    /**
     * The models no cheaper model beats on intelligence: cheapest first, a model whose index is above every strictly
     * cheaper one's (models of the same price do not beat each other).
     *
     * @param array<string, OpenRouterModel> $all
     * @param array<string, float>           $costs by model id
     *
     * @return array<string, true> by model id
     */
    private function bestAtTheirPrice(array $all, array $costs): array
    {
        asort($costs);
        $best = [];
        // Best index among the strictly cheaper models, and among those of the price being read.
        $below = null;
        $atThisPrice = null;
        $price = null;
        foreach ($costs as $id => $cost) {
            if ($cost !== $price) {
                $below = null === $atThisPrice ? $below : max($below ?? $atThisPrice, $atThisPrice);
                $atThisPrice = null;
                $price = $cost;
            }
            $index = $all[$id]->intelligenceIndex;
            if (null === $index) {
                continue;
            }
            if (null === $below || $index > $below) {
                $best[$id] = true;
            }
            $atThisPrice = max($atThisPrice ?? $index, $index);
        }

        return $best;
    }

    /**
     * Providers of the open model, cheapest first; null when OpenRouter did not answer.
     *
     * @return list<OpenRouterEndpoint>|null
     */
    public function getEndpoints(): ?array
    {
        try {
            return '' === $this->open ? [] : $this->sortProviders($this->list->endpoints($this->open));
        } catch (ExceptionInterface|\InvalidArgumentException) {
            return null;
        }
    }

    /**
     * Intelligence points per cent of a turn at this provider of a model whose index is given; null: no index, free
     * or variable.
     */
    public function valueAt(OpenRouterEndpoint $endpoint, TurnProfile $profile, ?float $index): ?float
    {
        return self::value($index, $profile->cost($endpoint->pricing));
    }

    /**
     * Intelligence points per cent of a turn; null: no index, free or variable.
     */
    private static function value(?float $index, ?float $cost): ?float
    {
        return null !== $cost && $cost > 0 && null !== $index ? $index / ($cost * 100) : null;
    }

    public function getFetchedAt(): ?\DateTimeImmutable
    {
        return $this->list->fetchedAt();
    }

    public function getBilling(): OpenRouterBilling
    {
        return $this->billing;
    }

    /**
     * @param array<string, array{profile: TurnProfile, means: ?ProviderMeans, cost: ?float, seconds: ?float, value: ?float, best: bool}> $estimates
     *
     * @return \Closure(OpenRouterModel, OpenRouterModel): int
     */
    private function comparator(array $estimates): \Closure
    {
        $direction = $this->getDirection();
        // Variable prices (routers), unscored or free models: unknown, last.
        $key = match ($this->getSort()) {
            'name' => static fn (OpenRouterModel $model): string => $model->name,
            'cost' => static fn (OpenRouterModel $model): ?float => $estimates[$model->id]['cost'] ?? null,
            'value' => static fn (OpenRouterModel $model): ?float => $estimates[$model->id]['value'] ?? null,
            'duration' => static fn (OpenRouterModel $model): ?float => $estimates[$model->id]['seconds'] ?? null,
            'throughput' => static fn (OpenRouterModel $model): ?float => ($estimates[$model->id]['means'] ?? null)?->throughput,
            'latency' => static fn (OpenRouterModel $model): ?float => ($estimates[$model->id]['means'] ?? null)?->latency,
            'context' => static fn (OpenRouterModel $model): ?int => $model->contextLength,
            default => static fn (OpenRouterModel $model): ?float => $model->intelligenceIndex,
        };

        // Equal values: by name, A to Z.
        return static fn (OpenRouterModel $a, OpenRouterModel $b): int => self::compare($key($a), $key($b), $direction) ?: strnatcasecmp($a->name, $b->name);
    }

    /**
     * @param list<OpenRouterEndpoint> $endpoints
     *
     * @return list<OpenRouterEndpoint>
     */
    private function sortProviders(array $endpoints): array
    {
        $direction = $this->getProviderDirection();
        $profiles = $this->getProfiles();
        $profile = $profiles['models'][$this->open] ?? $profiles['typical'];
        $index = $this->list->find($this->open)?->intelligenceIndex;
        $key = match ($this->getProviderSort()) {
            'provider' => static fn (OpenRouterEndpoint $endpoint): string => $endpoint->providerName,
            'quantization' => static fn (OpenRouterEndpoint $endpoint): ?string => \in_array($endpoint->quantization, [null, 'unknown'], true) ? null : $endpoint->quantization,
            'context' => static fn (OpenRouterEndpoint $endpoint): ?int => $endpoint->contextLength,
            'output' => static fn (OpenRouterEndpoint $endpoint): float => $endpoint->pricing->completionPerMillion(),
            'cache' => static fn (OpenRouterEndpoint $endpoint): ?float => $endpoint->pricing->cacheReadPerMillion(),
            'turn' => static fn (OpenRouterEndpoint $endpoint): ?float => $profile->cost($endpoint->pricing),
            'value' => static fn (OpenRouterEndpoint $endpoint): ?float => self::value($index, $profile->cost($endpoint->pricing)),
            'uptime' => static fn (OpenRouterEndpoint $endpoint): ?float => $endpoint->uptimeLastDay,
            'latency' => static fn (OpenRouterEndpoint $endpoint): ?float => $endpoint->latency(),
            'throughput' => static fn (OpenRouterEndpoint $endpoint): ?float => $endpoint->throughput(),
            'tools' => static fn (OpenRouterEndpoint $endpoint): int => (int) $endpoint->supports('tools'),
            default => static fn (OpenRouterEndpoint $endpoint): float => $endpoint->pricing->promptPerMillion(),
        };
        usort($endpoints, static fn (OpenRouterEndpoint $a, OpenRouterEndpoint $b): int => self::compare($key($a), $key($b), $direction) ?: strnatcasecmp($a->providerName, $b->providerName));

        return $endpoints;
    }
}
