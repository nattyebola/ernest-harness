<?php

declare(strict_types=1);

namespace App\Eval;

use App\Entity\EvalAbandonedTrial;
use App\Entity\EvalTrial;
use App\Entity\TurnMetrics;
use App\Model\ModelCatalog;
use App\Model\ModelSelection;
use App\Repository\EvalSeriesRepository;
use App\Tool\SandboxSessions;
use App\Workspace\Workspace;
use App\Workspace\WorkspaceScope;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\AI\Agent\MessageStore\MessageStoreInterface;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\MessageInterface;
use Symfony\AI\Platform\Message\ToolCallMessage;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Runs one trial of a scenario: a new conversation in the shared workspace (like agent:chat without --user), its
 * steps in order, then the cleanup (history, work directory and library deleted, whatever happened). The trial's figures
 * stay: its EvalTrial row, the turn_metrics rows of its turns, its transcript in var/evals/<label>/.
 */
final readonly class EvalRunner
{
    // The vocabulary and the prompts exist in these languages; a file in another one talks to the agent in English.
    private const array LOCALES = ['en', 'fr'];

    public function __construct(
        private Phrases $phrases,
        private Workspace $workspace,
        private WorkspaceScope $workspaceScope,
        private MessageStoreInterface $store,
        private EntityManagerInterface $entityManager,
        private ModelCatalog $catalog,
        private ModelSelection $selection,
        private ClockInterface $clock,
        #[Autowire(env: 'APP_TIMEZONE')]
        private string $timezone,
        private Transcripts $transcripts,
        private SandboxSessions $sessions,
        private EvalSeriesRepository $series,
        private LockFactory $locks,
    ) {
    }

    /**
     * The lock a trial takes to write its results, and the deletion of its series to delete them: a few milliseconds
     * each, never the whole trial (two workers run trials of one series at the same time; the database lock store has
     * no shared lock).
     */
    public static function lockOf(LockFactory $locks, string $label): SharedLockInterface
    {
        return $locks->createLock('eval-series-'.$label, ttl: 30.0);
    }

    /**
     * @throws TrialRateLimited the provider's rate limit stopped it: not recorded as a trial (its paid calls are, as an
     *                          EvalAbandonedTrial)
     * @throws SeriesDeleted    the series was deleted before or during the trial: nothing of it is kept
     */
    public function run(EvalFeature $feature, EvalScenario $scenario, int $number, string $connector, string $label): EvalTrial
    {
        // Deleted while the trial waited in the queue: not a cent spent on it.
        if (0 === $this->series->count(['label' => $label])) {
            throw new SeriesDeleted($label);
        }
        $id = Uuid::v7();
        $trial = new Trial($number, $id, $this->workspace->conversationDirectoryOf(null, $id), $connector, \in_array($feature->language, self::LOCALES, true) ? $feature->language : 'en', $this->timezone);
        $filesystem = new Filesystem();
        $startedAt = $this->clock->now();
        // hrtime(): a monotonic duration, which neither Clock nor Stopwatch (microtime) measures.
        $start = hrtime(true);
        $verdict = Verdict::Ok;
        $checks = [];
        $error = null;
        $rateLimited = null;

        $filesystem->mkdir($trial->directory);
        $this->workspaceScope->enter(null, $id);
        try {
            foreach ($scenario->steps as $step) {
                $result = $this->phrases->step($step->key)->run($trial, $step->arguments, $step->text);
                if ($result instanceof CheckResult) {
                    $checks[] = ['phrase' => $step->phrase, 'verdict' => $result->verdict->value, 'detail' => $result->detail];
                    $verdict = $verdict->worst($result->verdict);
                }
            }
        } catch (\Throwable $e) {
            // A failed turn (timeout, tool limit…) or setup counts as a wrong trial, never as a dropped one; except the
            // provider's rate limit, which says nothing about the model: not recorded, thrown for the caller.
            $verdict = Verdict::Wrong;
            $error = $e::class.': '.$e->getMessage();
            $rateLimited = TrialRateLimited::in($e);
        } finally {
            $this->writeTranscript($label, $scenario, $trial, $checks, $error);
            // Its shell now, not after 10 minutes idle: a quick series would exhaust the sandbox.
            $this->sessions->stop($id);
            $this->store->delete($id);
            $filesystem->remove([$trial->directory, $this->workspace->trialLibraryOf($id)]);
            $this->workspaceScope->reset();
        }
        if ($rateLimited instanceof TrialRateLimited) {
            $this->keep($label, $id, new EvalAbandonedTrial($label, $scenario->title, $number, $id, $this->clock->now()));

            throw $rateLimited;
        }

        $row = new EvalTrial($label, $feature->file, $scenario->title, $number, $connector, $this->selection->model() ?? $this->catalog->modelOf($connector), $id, $verdict->value, $checks, $startedAt, intdiv(hrtime(true) - $start, 1_000_000), $error);
        $this->keep($label, $id, $row);

        return $row;
    }

    /**
     * Records the trial's row, unless its series was deleted during the trial: then removes what the trial left (the
     * turn_metrics of its turns, its transcript) rather than leave them without a series.
     *
     * @throws SeriesDeleted
     */
    private function keep(string $label, Uuid $conversationId, EvalTrial|EvalAbandonedTrial $row): void
    {
        $lock = self::lockOf($this->locks, $label);
        $lock->acquire(true);
        try {
            if (0 < $this->series->count(['label' => $label])) {
                $this->entityManager->persist($row);
                $this->entityManager->flush();

                return;
            }
            $this->entityManager->createQuery(\sprintf('DELETE FROM %s m WHERE m.conversationId = :id', TurnMetrics::class))
                ->setParameter('id', $conversationId, UuidType::NAME)
                ->execute();
            new Filesystem()->remove($this->transcripts->directoryOf($label));
        } finally {
            $lock->release();
        }

        throw new SeriesDeleted($label);
    }

    /**
     * The conversation as text, with the checks on top: what to read when a trial fails.
     *
     * @param list<array{phrase: string, verdict: string, detail: string}> $checks
     */
    private function writeTranscript(string $label, EvalScenario $scenario, Trial $trial, array $checks, ?string $error): void
    {
        $lines = [$scenario->title.' #'.$trial->number, 'conversation '.$trial->conversationId->toRfc4122(), ''];
        foreach ($checks as $check) {
            $lines[] = \sprintf('[%s] %s%s', strtoupper($check['verdict']), $check['phrase'], '' === $check['detail'] ? '' : ' ('.$check['detail'].')');
        }
        if (null !== $error) {
            $lines[] = '[ERROR] '.$error;
        }
        foreach ($this->store->load($trial->conversationId)->getMessages() as $message) {
            array_push($lines, '', ...$this->describe($message));
        }

        new Filesystem()->dumpFile($this->transcripts->pathOf($label, $scenario->title, $trial->number), implode("\n", $lines)."\n");
    }

    /**
     * @return list<string>
     */
    private function describe(MessageInterface $message): array
    {
        if ($message instanceof UserMessage) {
            return ['## user', (string) $message->asText()];
        }
        if ($message instanceof ToolCallMessage) {
            return ['## tool '.$message->getToolCall()->getName(), (string) $message->asText()];
        }
        if (!$message instanceof AssistantMessage) {
            return [];
        }
        $lines = ['## assistant', (string) $message->asText()];
        foreach ($message->getToolCalls() as $call) {
            $lines[] = '→ '.$call->getName().'('.json_encode($call->getArguments(), \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES).')';
        }

        return $lines;
    }
}
