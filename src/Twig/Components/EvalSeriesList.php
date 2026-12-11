<?php

declare(strict_types=1);

namespace App\Twig\Components;

use App\Entity\EvalSeries;
use App\Eval\EvalDeletion;
use App\Eval\SeriesScore;
use App\Eval\SeriesScores;
use App\Repository\EvalSeriesRepository;
use App\Repository\EvalTrialRepository;
use App\Twig\Components\Table\SortedPages;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\DefaultActionTrait;

use function Symfony\Component\String\u;

/**
 * The eval series (like the OpenRouter page): a search and a model filter, a table sorted by
 * its column headers, PER_PAGE rows a page; refreshed every few seconds while one is queued or running (Live polling).
 * A series is cancelled from its own page (EvalSeriesView). Finished series are deleted several at once:
 * ticked in the table (the selection stays across pages and searches), then "Delete" asks again in place.
 *
 * Usage: <twig:EvalSeriesList /> (admin pages only).
 */
#[AsLiveComponent]
// Live requests go to /_components, outside the /admin access rule: each one runs the component as a controller.
#[IsGranted('ROLE_ADMIN')]
final class EvalSeriesList extends AbstractController
{
    use DefaultActionTrait;
    use SortedPages;

    /** Sortable columns, each with the direction of a first press. */
    public const array SORTS = ['date' => 'desc', 'label' => 'asc', 'model' => 'asc', 'score' => 'desc', 'cost' => 'asc'];

    public const int PER_PAGE = 15;

    /** Searched in the label, the model and the files' names. */
    #[LiveProp(writable: true, onUpdated: 'firstPage', url: true)]
    public string $query = '';

    /** A model's name, '' for every model. */
    #[LiveProp(writable: true, onUpdated: 'firstPage', url: true)]
    public string $model = '';

    /** A key of SORTS, set by sortBy(); anything else sorts by date. */
    #[LiveProp(url: true)]
    public string $sort = 'date';

    #[LiveProp(url: true)]
    public string $direction = 'desc';

    /** From 1; out of range shows the nearest page. */
    #[LiveProp(url: true)]
    public int $page = 1;

    /**
     * Ids of the ticked series (strings: checkboxes send strings); a series still running cannot be ticked.
     *
     * @var array<mixed>
     */
    #[LiveProp(writable: true, onUpdated: 'cancelDelete')]
    public array $selected = [];

    /** "Delete" pressed: the confirmation replaces it. */
    #[LiveProp]
    public bool $confirming = false;

    /** Series deleted by the last confirmation, said once in the status sentence. */
    #[LiveProp]
    public int $deleted = 0;

    /** @var list<EvalSeries>|null */
    private ?array $all = null;

    /** @var list<array{series: EvalSeries, ok: int, trials: int, cost: float, score: SeriesScore|null}>|null */
    private ?array $rows = null;

    public function __construct(
        private readonly EvalSeriesRepository $series,
        private readonly EvalTrialRepository $trials,
        private readonly SeriesScores $scores,
        private readonly EvalDeletion $deletion,
    ) {
    }

    /** The header's box: ticks every finished series of the page, or unticks them when they all are. */
    #[LiveAction]
    public function selectPage(): void
    {
        $ids = array_map(
            static fn (array $row): string => (string) $row['series']->getId(),
            array_filter($this->pageOf($this->getRows()), static fn (array $row): bool => $row['series']->isClosed()),
        );
        $selected = $this->getSelectedIds();
        $this->selected = [] !== $ids && [] === array_diff($ids, $selected)
            ? array_values(array_diff($selected, $ids))
            : array_values(array_unique([...$selected, ...$ids]));
        $this->cancelDelete();
    }

    #[LiveAction]
    public function unselect(): void
    {
        $this->selected = [];
        $this->cancelDelete();
    }

    #[LiveAction]
    public function askDelete(): void
    {
        $this->confirming = [] !== $this->getSelectedSeries();
    }

    #[LiveAction]
    public function cancelDelete(): void
    {
        $this->confirming = false;
        $this->deleted = 0;
    }

    #[LiveAction]
    public function delete(): void
    {
        $this->deleted = $this->deletion->delete($this->getSelectedSeries());
        $this->selected = [];
        $this->confirming = false;
        $this->all = null;
        $this->rows = null;
        $this->firstPage();
    }

    /**
     * The ticked series that still exist and are finished.
     *
     * @return list<EvalSeries>
     */
    public function getSelectedSeries(): array
    {
        $ids = $this->getSelectedIds();

        return array_values(array_filter($this->all(), static fn (EvalSeries $series): bool => $series->isClosed() && \in_array((string) $series->getId(), $ids, true)));
    }

    /**
     * @return list<string>
     */
    public function getSelectedIds(): array
    {
        return array_values(array_filter(array_map(static fn (mixed $id): string => \is_scalar($id) ? (string) $id : '', $this->selected), static fn (string $id): bool => '' !== $id));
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

    public function getSort(): string
    {
        return isset(self::SORTS[$this->sort]) ? $this->sort : 'date';
    }

    public function getDirection(): string
    {
        return \in_array($this->direction, ['asc', 'desc'], true) ? $this->direction : self::SORTS[$this->getSort()];
    }

    /**
     * The series matching the search and the model, sorted (unknown scores last, ties newest first).
     *
     * @return list<array{series: EvalSeries, ok: int, trials: int, cost: float, score: SeriesScore|null}>
     */
    public function getRows(): array
    {
        if (null !== $this->rows) {
            return $this->rows;
        }
        $all = $this->all();
        $labels = array_map(static fn (EvalSeries $series): string => $series->getLabel(), $all);
        // One query each, whatever the number of series: this list is polled every 5 s while one runs.
        $counts = $this->trials->countsOf($labels);
        $costs = $this->trials->costsOf($labels);
        $scores = $this->scores->of($all);

        $query = u($this->query)->trim()->toString();
        $rows = [];
        foreach ($all as $series) {
            $label = $series->getLabel();
            if ('' !== $this->model && $series->getModel() !== $this->model) {
                continue;
            }
            if ('' !== $query && !u($label.' '.$series->getModel().' '.implode(' ', $series->getFiles()))->ignoreCase()->containsAny($query)) {
                continue;
            }
            $rows[] = [
                'series' => $series,
                'ok' => $counts[$label]['ok'] ?? 0,
                'trials' => $counts[$label]['trials'] ?? 0,
                'cost' => $costs[$label] ?? 0.0,
                'score' => $scores[$label] ?? null,
            ];
        }

        $direction = $this->getDirection();
        // The list is already newest first: usort keeps that order for equal values.
        usort($rows, fn (array $a, array $b): int => self::compare($this->sortKey($a), $this->sortKey($b), $direction));

        return $this->rows = $rows;
    }

    /**
     * The value of a row in the sorted column (null: unknown, last).
     *
     * @param array{series: EvalSeries, ok: int, trials: int, cost: float, score: SeriesScore|null} $row
     */
    private function sortKey(array $row): float|int|string|null
    {
        return match ($this->getSort()) {
            'label' => $row['series']->getLabel(),
            'model' => $row['series']->getModel(),
            'score' => $row['score']?->rate,
            'cost' => $row['cost'],
            default => $row['series']->getCreatedAt()->getTimestamp(),
        };
    }

    /**
     * Every model that has a series, for the filter.
     *
     * @return list<string>
     */
    public function getModels(): array
    {
        $models = array_values(array_unique(array_map(static fn (EvalSeries $series): string => $series->getModel(), $this->all())));
        natcasesort($models);

        return array_values($models);
    }

    /** Total number of series, whatever the search. */
    public function getTotal(): int
    {
        return \count($this->all());
    }

    public function isActive(): bool
    {
        return [] !== array_filter($this->all(), static fn (EvalSeries $series): bool => !$series->isClosed());
    }

    /**
     * Every series, read once per render (a Live Component is created for each render: nothing is kept across requests).
     *
     * @return list<EvalSeries>
     */
    private function all(): array
    {
        return $this->all ??= $this->series->latest(null);
    }
}
