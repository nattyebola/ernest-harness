<?php

declare(strict_types=1);

namespace App\Tests\Eval;

use App\Chat\TurnResult;
use App\Eval\Step\AnswerDiagram;
use App\Eval\Step\AnswerWithoutDiagram;
use App\Eval\Trial;
use App\Eval\Verdict;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

/**
 * "the answer contains a diagram" / "contains no diagram" (evals/schemas.feature): a Mermaid block in the last answer.
 */
final class DiagramStepsTest extends TestCase
{
    public function testADiagramIsAMermaidBlockOfTheLastAnswer(): void
    {
        $trial = new Trial(1, Uuid::v7(), sys_get_temp_dir(), 'ollama-1', 'fr', 'Europe/Paris');
        $trial->addTurn($this->answer("Le cycle de l'eau :\n\n```mermaid\nflowchart LR\n  Mer --> Nuage --> Pluie --> Mer\n```"));

        self::assertSame(Verdict::Ok, new AnswerDiagram()->run($trial, [], null)->verdict);
        self::assertSame(Verdict::Wrong, new AnswerWithoutDiagram()->run($trial, [], null)->verdict);

        $trial->addTurn($this->answer("12 × 7 = 84. Un schéma s'écrirait dans un bloc ```mermaid, inutile ici.\n\n```bash\necho 84\n```"));

        self::assertSame(Verdict::Wrong, new AnswerDiagram()->run($trial, [], null)->verdict, 'Only the last answer counts, and only a real block.');
        self::assertSame(Verdict::Ok, new AnswerWithoutDiagram()->run($trial, [], null)->verdict);
    }

    private function answer(string $answer): TurnResult
    {
        return new TurnResult($answer, $answer, [], 0, null, 'answered', 1);
    }
}
