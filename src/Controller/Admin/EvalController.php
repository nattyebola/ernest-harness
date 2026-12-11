<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\EvalSeries;
use App\Entity\EvalTrial;
use App\Eval\Transcripts;
use App\Model\ModelCatalog;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Admin page "Evals": the series queued from the Models and OpenRouter pages (EvalSeriesList, EvalLauncher), and the
 * results of one series, compared with another if asked.
 */
#[Route('/admin/evals')]
#[IsGranted('ROLE_ADMIN')]
final class EvalController extends AbstractController
{
    #[Route('', name: 'admin_eval_index', methods: ['GET'])]
    public function index(): Response
    {
        return $this->render('admin/eval/index.html.twig');
    }

    /**
     * The form of a new series, for a connector (section "Connectors") or an OpenRouter model and provider through an OpenRouter
     * connector (OpenRouter page).
     */
    #[Route('/new', name: 'admin_eval_new', methods: ['GET'])]
    public function new(ModelCatalog $catalog, #[MapQueryParameter] ?string $connector = null, #[MapQueryParameter] ?string $model = null, #[MapQueryParameter] ?string $provider = null): Response
    {
        return $this->render('admin/eval/new.html.twig', ['connector' => $connector ?? $catalog->defaultName() ?? '', 'model' => $model, 'provider' => $provider]);
    }

    /**
     * A series' results (EvalSeriesView: its band, its scenarios, the comparison with another series).
     */
    #[Route('/{id<\d+>}', name: 'admin_eval_show', methods: ['GET'])]
    public function show(EvalSeries $series, #[MapQueryParameter] ?string $compare = null): Response
    {
        return $this->render('admin/eval/show.html.twig', ['series' => $series, 'compare' => $compare ?? '']);
    }

    /**
     * A trial's transcript as text: the path comes from the database, never from the request.
     */
    #[Route('/trials/{id<\d+>}/transcript', name: 'admin_eval_transcript', methods: ['GET'])]
    public function transcript(#[MapEntity] EvalTrial $trial, Transcripts $transcripts, Filesystem $filesystem): Response
    {
        try {
            $content = $filesystem->readFile($transcripts->pathOf($trial->getLabel(), $trial->getScenario(), $trial->getNumber()));
        } catch (IOException $e) {
            throw $this->createNotFoundException(previous: $e);
        }

        return new Response($content, headers: ['Content-Type' => 'text/plain; charset=utf-8', 'X-Content-Type-Options' => 'nosniff']);
    }
}
