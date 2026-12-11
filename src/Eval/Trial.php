<?php

declare(strict_types=1);

namespace App\Eval;

use App\Chat\TurnResult;
use Symfony\Component\Uid\UuidV7;

use function Symfony\Component\String\u;

/**
 * One run of a scenario: its own conversation and work directory (scratch/), the turns it made, and what its setup
 * steps remembered for its checks (expected amounts…). Built and cleaned up by EvalRunner; never shared.
 */
final class Trial
{
    /** @var list<TurnResult> */
    private array $turns = [];

    /** @var array<string, mixed> */
    private array $facts = [];

    /**
     * @param int    $number    1 to N: also the seed of generated data, so that run n gets the same data every time
     * @param string $directory absolute path of the conversation's work directory (scratch/ for the model)
     */
    public function __construct(
        public readonly int $number,
        public readonly UuidV7 $conversationId,
        public readonly string $directory,
        public readonly string $connector,
        public readonly string $locale,
        public readonly string $timezone,
    ) {
    }

    /**
     * A path inside the work directory, from one relative to scratch/ ("notes.txt", "scratch/notes.txt").
     */
    public function path(string $relative): string
    {
        $relative = u($relative)->trimStart('/')->replaceMatches('#^(scratch/)+#', '')->toString();
        if ('' === $relative || str_contains('/'.$relative.'/', '/../')) {
            throw new \InvalidArgumentException(\sprintf('"%s" is not a path inside scratch/.', $relative));
        }

        return $this->directory.'/'.$relative;
    }

    public function addTurn(TurnResult $turn): void
    {
        $this->turns[] = $turn;
    }

    /**
     * @return list<TurnResult>
     */
    public function turns(): array
    {
        return $this->turns;
    }

    public function lastTurn(): TurnResult
    {
        return $this->turns[\count($this->turns) - 1] ?? throw new \LogicException('No question was asked before this check.');
    }

    public function remember(string $key, mixed $value): void
    {
        $this->facts[$key] = $value;
    }

    public function recall(string $key): mixed
    {
        return \array_key_exists($key, $this->facts) ? $this->facts[$key] : throw new \LogicException(\sprintf('Nothing prepared "%s" for this check.', $key));
    }
}
