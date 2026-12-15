<?php

declare(strict_types=1);

namespace App\Twig\Components;

use App\Entity\Connector;
use App\Eval\SeriesScore;
use App\Eval\SeriesScores;
use App\Model\ConnectorBackends;
use App\Model\Connectors;
use App\Model\ConnectorType;
use App\Model\ModelAvailability;
use App\Model\ModelCatalog;
use App\Model\OllamaDownloads;
use App\Model\OllamaFit;
use App\Model\OllamaMemory;
use App\Model\OllamaModels;
use App\Repository\ConnectorRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\DefaultActionTrait;
use Symfony\UX\LiveComponent\Metadata\UrlMapping;

/**
 * Admin section "Connectors": the chat connectors as a compact list, and below it the panel of
 * the selected one (its key in the URL: ?connector=) with its model, its global switch and its
 * actions; adding one; an Ollama connector's model form (download, with its progress: the component polls while a
 * download is pending); the models on Ollama's disk no connector uses, which can be deleted. Turning a connector off
 * removes its model for everyone (and frees the GPU if it is local).
 *
 * Each type depends on its service (ConnectorBackends): while Ollama does not answer, or no
 * OpenRouter key is set, adding a connector of that type is greyed out with a note saying why, and its connectors stay
 * listed, marked unavailable (they can still be renamed, turned off or deleted).
 *
 * Usage: <twig:ConnectorList />
 */
#[AsLiveComponent]
// Live requests go to /_components, outside the /admin access rule: each one runs the component as a controller.
#[IsGranted('ROLE_ADMIN')]
final class ConnectorList extends AbstractController
{
    use DefaultActionTrait;

    /** @var array{rows: list<array{connector: Connector, conversations: int, up: bool, loaded: bool|null, progress: array{completed: int, total: int}|null, evaluation: array{series: \App\Entity\EvalSeries, score: SeriesScore}|null}>, up: array<string, bool>}|null */
    private ?array $state = null;

    public function __construct(
        private readonly ConnectorRepository $connectors,
        private readonly Connectors $actions,
        private readonly ModelAvailability $availability,
        private readonly OllamaMemory $ollama,
        private readonly OllamaDownloads $downloads,
        private readonly OllamaFit $fit,
        private readonly ModelCatalog $catalog,
        private readonly SeriesScores $scores,
        private readonly ConnectorBackends $backends,
    ) {
    }

    /** Key of the connector whose panel is shown; '' or an unknown key: none, until a line is chosen (a panel that
     * opens on a click says which connector it is about). Set by
     * select() and the actions, kept in the URL so that the page can be linked to and reloaded. */
    #[LiveProp(url: new UrlMapping(as: 'connector'))]
    public string $selected = '';

    /**
     * Shows that connector's panel; a form opened in the former one closes.
     */
    #[LiveAction]
    public function select(#[LiveArg] string $key): void
    {
        $this->connectors->findByKey($key) ?? throw new NotFoundHttpException();
        $this->selected = $key;
        $this->editing = '';
        $this->modelName = '';
        $this->naming = '';
        $this->pseudonym = '';
    }

    #[LiveAction]
    public function toggle(#[LiveArg] string $key, #[LiveArg] bool $enabled): void
    {
        $connector = $this->connectors->findByKey($key) ?? throw new NotFoundHttpException();
        if (null === $connector->getModel()) {
            throw new NotFoundHttpException();
        }

        $this->availability->setEnabled($key, $enabled, $this->getUser()?->getUserIdentifier() ?? '');
        $this->selected = $key;
        $this->state = null;
    }

    /**
     * A new OpenRouter connector: its model is chosen on the page "OpenRouter" right away.
     */
    #[LiveAction]
    public function addOpenRouter(): \Symfony\Component\HttpFoundation\RedirectResponse
    {
        $this->assertUp(ConnectorType::OpenRouter);
        $connector = $this->actions->add(ConnectorType::OpenRouter, $this->getUser()?->getUserIdentifier() ?? '');

        return $this->redirectToRoute('admin_openrouter', ['connector' => $connector->getKey()]);
    }

    /** Key of the Ollama connector whose model form is open; '' for none. Set by the actions
     * only: never writable from the browser. */
    #[LiveProp]
    public string $editing = '';

    /** The model name typed in that form. */
    #[LiveProp(writable: true)]
    public string $modelName = '';

    /** Unused stored model whose deletion waits for a confirmation; '' for none. */
    #[LiveProp]
    public string $confirming = '';

    /** Why the last download was refused (a VramCheck verdict or "invalid_name"), this render only. */
    public ?string $refusal = null;

    /** @var array<string, float> gigabytes of the refusal's message (need, available) */
    public array $refusalDetails = [];

    /**
     * A new Ollama connector: its model form opens at once.
     */
    #[LiveAction]
    public function addOllama(): void
    {
        $this->assertUp(ConnectorType::Ollama);
        $this->editing = $this->actions->add(ConnectorType::Ollama, $this->getUser()?->getUserIdentifier() ?? '')->getKey();
        $this->selected = $this->editing;
        $this->modelName = '';
        $this->naming = '';
        $this->state = null;
    }

    #[LiveAction]
    public function edit(#[LiveArg] string $key): void
    {
        $this->assertUp(ConnectorType::Ollama);
        $this->editing = $key;
        $this->selected = $key;
        $this->modelName = '';
        $this->confirming = '';
        $this->naming = '';
    }

    #[LiveAction]
    public function cancelEdit(): void
    {
        $this->editing = '';
        $this->modelName = '';
        $this->confirming = '';
        $this->naming = '';
        $this->pseudonym = '';
    }

    /** Key of the connector whose pseudonym form is open; '' for none. Set by the actions only. */
    #[LiveProp]
    public string $naming = '';

    /** The pseudonym typed in that form. */
    #[LiveProp(writable: true)]
    public string $pseudonym = '';

    /** Why the last pseudonym was refused (Connectors::PSEUDONYM_*), this render only. */
    public ?string $pseudonymRefusal = null;

    /**
     * Opens the connector's pseudonym form, filled with its current one.
     */
    #[LiveAction]
    public function name(#[LiveArg] string $key): void
    {
        $connector = $this->connectors->findByKey($key) ?? throw new NotFoundHttpException();
        $this->naming = $key;
        $this->selected = $key;
        $this->pseudonym = $connector->getPseudonym() ?? '';
        $this->editing = '';
        $this->confirming = '';
    }

    /**
     * Saves the typed pseudonym (blank: the technical name again); refused, the form stays open with the reason.
     */
    #[LiveAction]
    public function saveName(): void
    {
        $connector = $this->connectors->findByKey($this->naming) ?? throw new NotFoundHttpException();
        $this->pseudonymRefusal = $this->actions->rename($connector, $this->pseudonym, $this->getUser()?->getUserIdentifier() ?? '');
        if (null !== $this->pseudonymRefusal) {
            return;
        }
        $this->naming = '';
        $this->pseudonym = '';
        $this->state = null;
    }

    /**
     * Downloads the typed model for the open connector, if it fits in the VRAM (OllamaFit); the connector keeps its
     * current model until the download succeeds.
     */
    #[LiveAction]
    public function download(): void
    {
        $connector = $this->connectors->findByKey($this->editing);
        if (ConnectorType::Ollama !== $connector?->getType()) {
            throw new NotFoundHttpException();
        }
        $this->assertUp(ConnectorType::Ollama);
        try {
            $check = $this->actions->download($connector, trim($this->modelName), $this->getUser()?->getUserIdentifier() ?? '');
        } catch (\InvalidArgumentException) {
            $this->refusal = 'invalid_name';

            return;
        }
        if (!$check->allows()) {
            $this->refusal = $check->verdict;
            $this->refusalDetails = ['need' => round(($check->need ?? 0) / 1e9, 1), 'available' => round(($check->available ?? 0) / 1e9, 1)];

            return;
        }
        $this->editing = '';
        $this->modelName = '';
        $this->state = null;
    }

    /**
     * The harness's default model from now on: the console's, and a new conversation's first choice.
     */
    #[LiveAction]
    public function makeDefault(#[LiveArg] string $key): void
    {
        $connector = $this->connectors->findByKey($key) ?? throw new NotFoundHttpException();
        try {
            $this->actions->makeDefault($connector, $this->getUser()?->getUserIdentifier() ?? '');
        } catch (\InvalidArgumentException) {
            throw new NotFoundHttpException();
        }
        $this->selected = $key;
        $this->state = null;
    }

    /**
     * The connector chosen as the default, even while its service is down (the admin's choice stands; conversations
     * meanwhile get ModelCatalog::defaultName()'s stand-in); without a choice, the one the harness uses.
     */
    public function getDefaultKey(): ?string
    {
        $chosen = array_find($this->connectors->ordered(), static fn (Connector $connector): bool => $connector->isDefault() && null !== $connector->getModel());

        return $chosen?->getKey() ?? $this->catalog->defaultName();
    }

    /**
     * Stops waiting for a download (one interrupted by a worker restart never ends).
     */
    #[LiveAction]
    public function cancelDownload(#[LiveArg] string $key): void
    {
        $connector = $this->connectors->findByKey($key) ?? throw new NotFoundHttpException();
        $this->actions->cancelDownload($connector, $this->getUser()?->getUserIdentifier() ?? '');
        $this->selected = $key;
        $this->state = null;
    }

    #[LiveAction]
    public function confirmDelete(#[LiveArg] string $name): void
    {
        $this->confirming = $name;
    }

    /**
     * Deletes a stored model no connector uses (space taken back on the disk).
     */
    #[LiveAction]
    public function deleteUnused(#[LiveArg] string $name): void
    {
        if (\array_key_exists($name, $this->getUnusedModels())) {
            $this->actions->deleteUnusedModel($name);
        }
        $this->confirming = '';
        $this->state = null;
    }

    public function isDownloading(): bool
    {
        return array_any($this->getRows(), static fn (array $row): bool => null !== $row['connector']->getPendingModel());
    }

    public function getLibraryUrl(): string
    {
        return $this->fit->libraryUrl();
    }

    /**
     * Gigabytes of VRAM Ollama may use; null: no readable GPU.
     */
    public function getAvailableVram(): ?float
    {
        $available = $this->fit->available();

        return null === $available ? null : $available / 1e9;
    }

    /**
     * @return array<string, int> models on Ollama's disk that no connector uses, with their size in bytes
     */
    public function getUnusedModels(): array
    {
        return $this->actions->unusedModels();
    }

    /**
     * @return list<array{connector: Connector, conversations: int, up: bool, loaded: bool|null, progress: array{completed: int, total: int}|null, evaluation: array{series: \App\Entity\EvalSeries, score: SeriesScore}|null}>
     */
    public function getRows(): array
    {
        return $this->state()['rows'];
    }

    /**
     * The row whose panel is shown: the selected connector; null: none chosen yet, or an unknown key.
     *
     * @return array{connector: Connector, conversations: int, up: bool, loaded: bool|null, progress: array{completed: int, total: int}|null, evaluation: array{series: \App\Entity\EvalSeries, score: SeriesScore}|null}|null
     */
    public function getSelectedRow(): ?array
    {
        return array_find($this->getRows(), fn (array $row): bool => $this->selected === $row['connector']->getKey());
    }

    /**
     * Whether the service behind this connector type answers (ConnectorBackends), once per render.
     */
    public function isUp(string $type): bool
    {
        return $this->state()['up'][$type] ?? false;
    }

    /**
     * @return array{rows: list<array{connector: Connector, conversations: int, up: bool, loaded: bool|null, progress: array{completed: int, total: int}|null, evaluation: array{series: \App\Entity\EvalSeries, score: SeriesScore}|null}>, up: array<string, bool>}
     */
    private function state(): array
    {
        if (null !== $this->state) {
            return $this->state;
        }

        $connectors = $this->connectors->ordered();
        $up = [
            ConnectorType::OpenRouter->value => $this->backends->isUp(ConnectorType::OpenRouter),
            ConnectorType::Ollama->value => $this->backends->isUp(ConnectorType::Ollama),
        ];
        $hasOllama = array_any($connectors, static fn (Connector $connector): bool => ConnectorType::Ollama === $connector->getType());
        $loaded = $hasOllama && $up[ConnectorType::Ollama->value] ? $this->ollama->loadedModels() : null;
        $evaluations = $this->scores->latestPerModel();
        $rows = array_map(fn (Connector $connector): array => [
            // The latest finished eval series of its model, with its global score.
            'evaluation' => $evaluations[$connector->getModel() ?? ''] ?? null,
            'connector' => $connector,
            'conversations' => $this->actions->conversationsOf($connector),
            'up' => $up[$connector->getType()->value] ?? false,
            'progress' => null === $connector->getPendingModel() || null === $connector->getId() ? null : $this->downloads->progressOf($connector->getId()),
            // null: not applicable (online model, no model yet) or unknown (Ollama unreachable).
            'loaded' => ConnectorType::Ollama === $connector->getType() && null !== $loaded && null !== $connector->getModel() ? array_any($loaded, static fn (string $name): bool => OllamaModels::isSame($name, $connector->getModel())) : null,
        ], $connectors);

        return $this->state = ['rows' => $rows, 'up' => $up];
    }

    /**
     * The buttons are greyed out while the service is down: a request that gets here anyway is refused.
     */
    private function assertUp(ConnectorType $type): void
    {
        if (!$this->backends->isUp($type)) {
            throw new BadRequestHttpException(\sprintf('The %s service does not answer.', $type->value));
        }
    }
}
