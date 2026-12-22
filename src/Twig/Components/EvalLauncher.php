<?php

declare(strict_types=1);

namespace App\Twig\Components;

use App\Entity\User;
use App\Eval\EvalCatalog;
use App\Eval\EvalEstimator;
use App\Eval\EvalFeature;
use App\Eval\EvalQueue;
use App\Model\ModelCatalog;
use App\SystemPrompt\SystemPrompts;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\DefaultActionTrait;

/**
 * Queues an eval series (EvalQueue) for a connector's model, or for an OpenRouter model pinned on one provider: the eval files to
 * run, the runs per scenario, and for a paid model the cost cap (entered at launch,
 * proposed at 1.5 × the estimate).
 *
 * Usage: <twig:EvalLauncher connector="1" model="qwen/qwen4-max" provider="alibaba" /> (admin pages only).
 */
#[AsLiveComponent]
// Live requests go to /_components, outside the /admin access rule: each one runs the component as a controller.
#[IsGranted('ROLE_ADMIN')]
final class EvalLauncher extends AbstractController
{
    use DefaultActionTrait;

    private const float CAP_MARGIN = 1.5;

    /** The connector's key (ModelCatalog name). */
    #[LiveProp]
    public string $connector = '';

    #[LiveProp]
    public ?string $model = null;

    #[LiveProp]
    public ?string $provider = null;

    /** @var list<string> */
    #[LiveProp(writable: true)]
    public array $files = [];

    #[LiveProp(writable: true)]
    public int $runs = 10;

    /** The cap in dollars, as typed (empty: 1.5 × the estimate). */
    #[LiveProp(writable: true)]
    public string $maxCost = '';

    /** With the admins' additional instructions (EvalQueue::enqueue()). */
    #[LiveProp(writable: true)]
    public bool $additions = false;

    public ?string $error = null;

    public function __construct(
        private readonly EvalCatalog $catalog,
        private readonly EvalEstimator $estimator,
        private readonly EvalQueue $queue,
        private readonly ModelCatalog $models,
        private readonly SystemPrompts $systemPrompts,
    ) {
    }

    /**
     * Whether there are additional instructions to run with: no box to tick otherwise. Never "hasAdditions": the
     * PropertyAccess component would take it for the getter of $additions, and the box would show up ticked.
     */
    public function additionsExist(): bool
    {
        return $this->systemPrompts->hasAdditions();
    }

    /**
     * @return array<string, EvalFeature>
     */
    public function getEvalFiles(): array
    {
        return $this->catalog->all();
    }

    /**
     * @return list<string> the languages of the eval files ("en", "fr"), sorted: one selection button each
     */
    public function getLanguages(): array
    {
        $languages = array_unique(array_map(static fn (EvalFeature $feature): string => $feature->language, array_values($this->getEvalFiles())));
        sort($languages);

        return $languages;
    }

    /**
     * Replaces the selection with the files of one language, or with every file when none is given.
     */
    #[LiveAction]
    public function select(#[LiveArg] string $language = ''): void
    {
        $this->files = array_keys(array_filter(
            $this->getEvalFiles(),
            static fn (EvalFeature $feature): bool => '' === $language || $feature->language === $language,
        ));
    }

    #[LiveAction]
    public function clear(): void
    {
        $this->files = [];
    }

    public function isPaid(): bool
    {
        return $this->models->has($this->connector) && !$this->models->isLocal($this->connector);
    }

    /**
     * The model the series will use: the one given, else the connector's.
     */
    public function getModelName(): string
    {
        return $this->model ?? ($this->models->has($this->connector) ? $this->models->modelOf($this->connector) : '');
    }

    public function getTrials(): int
    {
        $files = $this->getEvalFiles();

        return array_sum(array_map(static fn (string $file): int => \count($files[$file]->scenarios ?? []), $this->files)) * max(0, $this->runs);
    }

    /**
     * The series' expected cost in dollars; null when unknown for one of the files (never run, no price).
     */
    public function getEstimate(): ?float
    {
        if (!$this->isPaid() || [] === $this->files) {
            return null;
        }
        $total = 0.0;
        foreach ($this->files as $file) {
            $perTrial = $this->estimator->perTrial($file, $this->getModelName());
            if (null === $perTrial) {
                return null;
            }
            $total += $perTrial * \count($this->getEvalFiles()[$file]->scenarios ?? []) * max(0, $this->runs);
        }

        return $total;
    }

    /**
     * The cap shown in the field: what the admin typed, else 1.5 × the estimate.
     */
    public function getCap(): string
    {
        $estimate = $this->getEstimate();

        return '' !== trim($this->maxCost) || null === $estimate ? $this->maxCost : number_format(ceil($estimate * self::CAP_MARGIN * 100) / 100, 2, '.', '');
    }

    #[LiveAction]
    public function launch(): ?RedirectResponse
    {
        $cap = null;
        if ($this->isPaid()) {
            $typed = str_replace(',', '.', trim($this->getCap()));
            if (!is_numeric($typed) || (float) $typed <= 0) {
                $this->error = 'admin.evals.cap_required';

                return null;
            }
            $cap = (float) $typed;
        }
        $user = $this->getUser();
        try {
            $series = $this->queue->enqueue($this->files, $this->connector, $this->model, null === $this->provider ? [] : [$this->provider], $this->runs, $cap, $user instanceof User ? $user : null, $this->additions);
        } catch (\InvalidArgumentException) {
            $this->error = 'admin.evals.invalid';

            return null;
        }
        $this->addFlash('success', 'admin.evals.queued');

        return $this->redirectToRoute('admin_eval_show', ['id' => $series->getId()]);
    }
}
