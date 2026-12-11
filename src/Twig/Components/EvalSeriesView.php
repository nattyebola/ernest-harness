<?php

declare(strict_types=1);

namespace App\Twig\Components;

use App\Entity\EvalSeries;
use App\Entity\EvalTrial;
use App\Eval\EvalQueue;
use App\Eval\SeriesComparison;
use App\Eval\SeriesScore;
use App\Eval\SeriesScores;
use App\Eval\Verdict;
use App\Eval\Wilson;
use App\Repository\EvalSeriesRepository;
use App\Repository\EvalTrialRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\DefaultActionTrait;

/**
 * One eval series: a band (score, state, cost, "Cancel", the series to compare with), then one
 * line per scenario with its trials as small squares; a scenario opens its failed trials in place (one at
 * a time, like a model's providers on the OpenRouter page), the passed ones on demand. Compared with another series,
 * the table gains its rate and whether the two differ. Polled every 5 s while the series is queued or running: the
 * open scenario is a prop, so a refresh keeps it open.
 *
 * Usage: <twig:EvalSeriesView :series="series" compare="…" /> (admin pages only).
 */
#[AsLiveComponent]
// Live requests go to /_components, outside the /admin access rule: each one runs the component as a controller.
#[IsGranted('ROLE_ADMIN')]
final class EvalSeriesView extends AbstractController
{
    use DefaultActionTrait;

    #[LiveProp]
    public EvalSeries $series;

    /** Label of the series to compare with, '' for none. */
    #[LiveProp(writable: true, url: true)]
    public string $compare = '';

    /** The scenario whose trials are shown, '' for none. */
    #[LiveProp(url: true)]
    public string $open = '';

    /** The open scenario shows its passed trials too. */
    #[LiveProp]
    public bool $everything = false;

    /** @var list<EvalTrial>|null */
    private ?array $trialList = null;

    /** @var array<string, SeriesScore>|null */
    private ?array $scored = null;

    public function __construct(
        private readonly EvalTrialRepository $trials,
        private readonly EvalSeriesRepository $allSeries,
        private readonly SeriesComparison $comparison,
        private readonly SeriesScores $scores,
        private readonly EvalQueue $queue,
    ) {
    }

    #[LiveAction]
    public function toggle(#[LiveArg] string $scenario): void
    {
        $this->open = $scenario === $this->open ? '' : $scenario;
        $this->everything = false;
    }

    #[LiveAction]
    public function showAll(): void
    {
        $this->everything = true;
    }

    #[LiveAction]
    public function cancel(): void
    {
        $this->queue->cancel($this->series);
    }

    public function getOther(): ?EvalSeries
    {
        if ('' === $this->compare || $this->compare === $this->series->getLabel()) {
            return null;
        }

        return $this->allSeries->findOneBy(['label' => $this->compare]);
    }

    /**
     * The other series a user may compare with, newest first.
     *
     * @return list<EvalSeries>
     */
    public function getOthers(): array
    {
        return array_values(array_filter($this->allSeries->latest(null), fn (EvalSeries $candidate): bool => $candidate->getId() !== $this->series->getId()));
    }

    public function getScore(): ?SeriesScore
    {
        return $this->scored()[$this->series->getLabel()] ?? null;
    }

    public function getOtherScore(): ?SeriesScore
    {
        $other = $this->getOther();

        return $other instanceof EvalSeries ? $this->scored()[$other->getLabel()] ?? null : null;
    }

    public function getCost(): float
    {
        return $this->trials->costOf($this->series->getLabel());
    }

    /**
     * One line per scenario, in the order they ran; with a comparison, the other series' scenarios too.
     * mine: this series' figures (null: not in it); other: the compared series' rate (null: none or not in it);
     * different: their 95 % intervals do not overlap (null: no comparison).
     *
     * @return list<array{scenario: string, mine: array{trials: int, ok: int, extra: int, low: float, high: float, seconds: float, toolCalls: float, completionTokens: float, cost: float|null}|null, other: array{ok: int, trials: int, extra: int, low: float, high: float}|null, different: bool|null}>
     */
    public function getRows(): array
    {
        $mine = [];
        foreach ($this->trials->summary($this->series->getLabel()) as $row) {
            [$low, $high] = Wilson::interval($row['ok'], $row['trials']);
            $mine[$row['scenario']] = ['trials' => $row['trials'], 'ok' => $row['ok'], 'extra' => $row['extra'], 'low' => $low, 'high' => $high, 'seconds' => $row['seconds'], 'toolCalls' => $row['toolCalls'], 'completionTokens' => $row['completionTokens'], 'cost' => $row['cost']];
        }
        $other = $this->getOther();
        if (!$other instanceof EvalSeries) {
            return array_map(static fn (string $scenario, array $row): array => ['scenario' => $scenario, 'mine' => $row, 'other' => null, 'different' => null], array_keys($mine), $mine);
        }

        $rows = [];
        foreach ($this->comparison->compare($other->getLabel(), $this->series->getLabel()) as $row) {
            $before = $row['before'];
            $rows[] = [
                'scenario' => $row['scenario'],
                'mine' => $mine[$row['scenario']] ?? null,
                'other' => null === $before ? null : ['ok' => $before['ok'], 'trials' => $before['trials'], 'extra' => $before['extra'], 'low' => $before['low'], 'high' => $before['high']],
                'different' => $row['different'],
            ];
        }

        return $rows;
    }

    /**
     * The verdicts of each scenario's trials, in their order ("ok", "extra", "wrong"), for the squares.
     *
     * @return array<string, list<string>>
     */
    public function getVerdicts(): array
    {
        $verdicts = [];
        foreach ($this->trialList() as $trial) {
            $verdicts[$trial->getScenario()][] = $trial->getVerdict();
        }

        return $verdicts;
    }

    /**
     * The open scenario's trials: failed ones, the passed ones (EXTRA included) too once asked.
     *
     * @return list<EvalTrial>
     */
    public function getOpenTrials(): array
    {
        return array_values(array_filter(
            $this->trialList(),
            fn (EvalTrial $trial): bool => $trial->getScenario() === $this->open && ($this->everything || !$this->passed($trial)),
        ));
    }

    /** Passed trials of the open scenario, hidden until asked. */
    public function getHiddenPassed(): int
    {
        if ($this->everything) {
            return 0;
        }

        return \count(array_filter($this->trialList(), fn (EvalTrial $trial): bool => $trial->getScenario() === $this->open && $this->passed($trial)));
    }

    private function passed(EvalTrial $trial): bool
    {
        return \in_array($trial->getVerdict(), Verdict::passedValues(), true);
    }

    /**
     * @return list<EvalTrial>
     */
    private function trialList(): array
    {
        return $this->trialList ??= $this->trials->findBy(['label' => $this->series->getLabel()], ['id' => 'ASC']);
    }

    /**
     * @return array<string, SeriesScore>
     */
    private function scored(): array
    {
        $other = $this->getOther();

        return $this->scored ??= $this->scores->of($other instanceof EvalSeries ? [$this->series, $other] : [$this->series]);
    }
}
