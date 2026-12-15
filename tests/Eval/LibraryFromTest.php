<?php

declare(strict_types=1);

namespace App\Tests\Eval;

use App\Eval\EvalData;
use App\Eval\Step\LibraryFrom;
use App\Eval\Trial;
use App\Workspace\Library;
use App\Workspace\Workspace;
use App\Workspace\WorkspaceScope;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Uid\Uuid;

/**
 * "la bibliothèque de "…"" (evals/bibliotheque.feature): the trial reads these documents, and never the admins'.
 */
final class LibraryFromTest extends KernelTestCase
{
    public function testTheTrialGetsTheseDocumentsOnly(): void
    {
        $container = self::getContainer();
        $workspace = $container->get(Workspace::class);
        new Filesystem()->dumpFile($workspace->library().'/de-cette-installation.md', 'x');
        $id = Uuid::v7();
        $trial = new Trial(1, $id, $workspace->conversationDirectoryOf(null, $id), '1', 'fr', 'Europe/Paris');
        $container->get(WorkspaceScope::class)->enter(null, $id);
        try {
            $step = new LibraryFrom($workspace, new EvalData(\dirname(__DIR__, 2).'/evals'));
            $step->run($trial, ['directory' => 'donnees/programmes'], null);

            self::assertSame(['/library/admin/programmes/cycle-2-mathematiques.md', '/library/admin/programmes/cycle-3-mathematiques.md'], $container->get(Library::class)->outline());

            $this->expectException(\InvalidArgumentException::class);
            $step->run($trial, ['directory' => '../docs'], null);
        } finally {
            $container->get(WorkspaceScope::class)->reset();
        }
    }
}
