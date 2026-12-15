<?php

declare(strict_types=1);

namespace App\Chat;

use App\Entity\Turn;
use App\Repository\TurnRepository;

/**
 * The agent turn queue: how many turns run before each one (the workers are shared by everyone).
 *
 * Read from the turn table, never from Messenger's: the queued turns in the order they
 * were sent, which is the order the workers take them, plus the running ones, which pass first whatever the number of
 * workers. A turn stopped while queued no longer counts. Other messages of the transport (an Ollama download, a cost to
 * read again) are not turns and are not counted.
 */
final readonly class TurnQueue
{
    public function __construct(private TurnRepository $turns)
    {
    }

    /**
     * Waiting turns, from next to last.
     *
     * @return list<Turn>
     */
    public function waiting(): array
    {
        return $this->turns->queue()[0];
    }

    /**
     * How many turns run before this one; null if it is not waiting (already picked up, finished, or unknown).
     */
    public function placeOf(string $turnId): ?int
    {
        // One read for the order and the running turns: apart, a turn picked up in between would count itself as
        // running ahead of itself ("your request is next" while it already runs).
        [$queued, $running] = $this->turns->queue();
        $position = array_find_key($queued, static fn (Turn $turn): bool => $turn->getId() === $turnId);

        return null === $position ? null : \count($running) + $position;
    }
}
