<?php

declare(strict_types=1);

namespace App\Twig\Components\Table;

use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;

/**
 * A Live Component's table sorted by its column headers and shown by pages (OpenRouterCatalog, EvalSeriesList; macros
 * in components/_table.html.twig). The component declares the page prop (`#[LiveProp(url: true)] public int $page`)
 * and the constant PER_PAGE.
 */
trait SortedPages
{
    public function firstPage(): void
    {
        $this->page = 1;
    }

    #[LiveAction]
    public function goTo(#[LiveArg] int $page): void
    {
        $this->page = $page;
    }

    /**
     * The rows of the page shown.
     *
     * @template T
     *
     * @param list<T> $rows the whole list, sorted
     *
     * @return list<T>
     */
    public function pageOf(array $rows): array
    {
        return \array_slice($rows, ($this->currentPage($rows) - 1) * self::PER_PAGE, self::PER_PAGE);
    }

    /**
     * The page shown, within the list's pages (a search may have shortened it).
     *
     * @param list<mixed> $rows
     */
    public function currentPage(array $rows): int
    {
        return max(1, min($this->page, $this->lastPage($rows)));
    }

    /**
     * @param list<mixed> $rows
     */
    public function lastPage(array $rows): int
    {
        return max(1, (int) ceil(\count($rows) / self::PER_PAGE));
    }

    /**
     * The page links: the first and last pages, the current one and its neighbours, null for a gap.
     *
     * @param list<mixed> $rows
     *
     * @return list<int|null>
     */
    public function pagesOf(array $rows): array
    {
        $current = $this->currentPage($rows);
        $last = $this->lastPage($rows);
        $pages = [];
        foreach (range(1, $last) as $page) {
            if (1 === $page || $last === $page || abs($page - $current) <= 1) {
                $pages[] = $page;
            } elseif (null !== end($pages)) {
                $pages[] = null;
            }
        }

        return $pages;
    }

    private function reverse(string $direction): string
    {
        return 'asc' === $direction ? 'desc' : 'asc';
    }

    /**
     * Compares two values of a column: unknown ones (null) last whatever the direction, then the column's order,
     * texts in natural order.
     */
    private static function compare(float|int|string|null $a, float|int|string|null $b, string $direction): int
    {
        if (null === $a || null === $b) {
            return (null === $a) <=> (null === $b);
        }
        $order = \is_string($a) && \is_string($b) ? strnatcasecmp($a, $b) : $a <=> $b;

        return 'desc' === $direction ? -$order : $order;
    }
}
