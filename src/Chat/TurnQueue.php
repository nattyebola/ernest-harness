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
     * Waiting turns, from next to last, with the number of turns that will run before each one, and how many of those
     * are of the same conversation (a second question waits for the first one, which the bubble says rather than
     * "1 request ahead of yours").
     *
     * @return list<array{turn: Turn, ahead: int, own: int}>
     */
    public function waiting(): array
    {
        // One read for the order and the running turns: apart, a turn picked up in between would count itself as
        // running ahead of itself ("your request is next" while it already runs).
        [$queued, $running] = $this->turns->queue();
        $before = $running;
        $waiting = [];
        foreach ($queued as $turn) {
            $conversation = $turn->getConversation()->getId();
            $own = \count(array_filter($before, static fn (Turn $earlier): bool => $earlier->getConversation()->getId() === $conversation));
            $waiting[] = ['turn' => $turn, 'ahead' => \count($before), 'own' => $own];
            $before[] = $turn;
        }

        return $waiting;
    }

    /**
     * This turn's place: the turns before it, and how many of them are of its conversation; null if it is not waiting
     * (already picked up, finished, or unknown).
     *
     * @return array{ahead: int, own: int}|null
     */
    public function placeOf(?string $turnId): ?array
    {
        foreach (null === $turnId ? [] : $this->waiting() as $entry) {
            if ($entry['turn']->getId() === $turnId) {
                return ['ahead' => $entry['ahead'], 'own' => $entry['own']];
            }
        }

        return null;
    }
}
