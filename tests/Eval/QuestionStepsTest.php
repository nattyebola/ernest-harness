<?php

declare(strict_types=1);

namespace App\Tests\Eval;

use App\Chat\TurnResult;
use App\Eval\CheckResult;
use App\Eval\Step\AnswerDiagram;
use App\Eval\Step\AnswerDiagramOrFigure;
use App\Eval\Step\AnswerFigure;
use App\Eval\Step\AnswerMap;
use App\Eval\Step\AnswerMovingScene;
use App\Eval\Step\AnswerQuestions;
use App\Eval\Step\AnswerScene;
use App\Eval\Step\AnswerSceneOrFigure;
use App\Eval\Step\AnswerWithoutChoices;
use App\Eval\Trial;
use App\Eval\Verdict;
use App\Markdown\TextSegments;
use App\Tests\Markdown\Blocks;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

/**
 * "the answer asks at least {count} questions with choices", "offers no choices", "holds a figure"
 * (evals/questions.feature): ```choices and ```svg blocks of the last answer the page can show.
 */
final class QuestionStepsTest extends TestCase
{
    public function testQuestionsAreReadableChoicesBlocksOfTheLastAnswer(): void
    {
        $trial = $this->trial("Deux questions.\n\n**1.** A ?\n\n```choices\n- Oui\n- Non\n```\n\n**2.** B ?\n\n```choices\n[ ] x\n[ ] y\n```");
        $questions = new AnswerQuestions(new TextSegments(Blocks::all()));

        self::assertSame(Verdict::Ok, $questions->run($trial, ['count' => '2'], null)->verdict);
        self::assertSame(Verdict::Wrong, $questions->run($trial, ['count' => '3'], null)->verdict);
        self::assertSame(Verdict::Wrong, new AnswerWithoutChoices()->run($trial, [], null)->verdict);

        $trial->addTurn($this->answer("A ?\n\n```choices\nOui ou non\n```"));
        self::assertSame(Verdict::Wrong, $questions->run($trial, ['count' => '1'], null)->verdict, 'A block the page shows as code asks nothing.');
        self::assertSame(Verdict::Wrong, new AnswerWithoutChoices()->run($trial, [], null)->verdict, 'Even unreadable, it is a choices block.');

        $trial->addTurn($this->answer('12 × 7 = 84.'));
        self::assertSame(Verdict::Ok, new AnswerWithoutChoices()->run($trial, [], null)->verdict);
    }

    public function testAFigureIsASvgBlockTheBrowserCanDraw(): void
    {
        $figure = new AnswerFigure(new TextSegments(Blocks::all()));
        $trial = $this->trial("Voici :\n\n```svg\n<svg viewBox=\"0 0 10 10\"><line x1=\"0\" y1=\"0\" x2=\"10\" y2=\"10\" stroke=\"black\"/></svg>\n```");
        self::assertSame(Verdict::Ok, $figure->run($trial, [], null)->verdict);

        $trial->addTurn($this->answer("Voici :\n\n```svg\n<svg><line></svg>\n```"));
        self::assertSame(Verdict::Wrong, $figure->run($trial, [], null)->verdict, 'Not XML: the page shows its code.');
    }

    public function testAChartIsADiagramOrAFigure(): void
    {
        $chart = new AnswerDiagramOrFigure(new AnswerDiagram(), new AnswerFigure(new TextSegments(Blocks::all())));
        $trial = $this->trial("```mermaid\nxychart-beta\n  bar [12, 14, 9, 16, 15]\n```");
        self::assertEquals(new CheckResult(Verdict::Ok, 'diagram'), $chart->run($trial, [], null));

        $trial->addTurn($this->answer("```svg\n<svg viewBox=\"0 0 10 10\"><rect width=\"2\" height=\"6\"/></svg>\n```"));
        self::assertEquals(new CheckResult(Verdict::Ok, 'figure'), $chart->run($trial, [], null));

        $trial->addTurn($this->answer('Tes notes : 12, 14, 9, 16 et 15.'));
        self::assertSame(Verdict::Wrong, $chart->run($trial, [], null)->verdict);
    }

    public function testAMapIsAReadableMapBlockWhosePlacesWereFound(): void
    {
        $map = new AnswerMap(new TextSegments(Blocks::all()));
        $trial = $this->trial("Voici :\n\n```map\nframe: France\npoint: Lyon\npoint: Arles (43.68, 4.63)\n```");
        self::assertEquals(new CheckResult(Verdict::Ok, '1 map(s), 0 place(s) not found'), $map->run($trial, [], null));

        $trial->addTurn($this->answer("```map\npoint: Lyon\npoint: Atlantide\n```"));
        self::assertEquals(new CheckResult(Verdict::Wrong, '1 map(s), 1 place(s) not found'), $map->run($trial, [], null));

        $trial->addTurn($this->answer("```map\nville: Lyon\n```"));
        self::assertSame(Verdict::Wrong, $map->run($trial, [], null)->verdict, 'Unreadable: the page shows its code.');
    }

    public function testAMovingSceneIsAReadableSceneBlockWithTime(): void
    {
        $scene = new AnswerScene(new TextSegments(Blocks::all()));
        $moving = new AnswerMovingScene(new TextSegments(Blocks::all()));
        $trial = $this->trial("Un cube :\n\n```scene\nbox: Cube | size 1\n```");
        self::assertEquals(new CheckResult(Verdict::Ok, '1 scene(s)'), $scene->run($trial, [], null));
        self::assertEquals(new CheckResult(Verdict::Wrong, '1 scene(s), 0 moving'), $moving->run($trial, [], null));

        $trial->addTurn($this->answer("```scene\nbox: Piston | size 1 | at 0, 2 + sin(t), 0\n```"));
        self::assertEquals(new CheckResult(Verdict::Ok, '1 scene(s), 1 moving'), $moving->run($trial, [], null));

        $trial->addTurn($this->answer("```scene\nring: Anneau | size 1\n```"));
        self::assertSame(Verdict::Wrong, $scene->run($trial, [], null)->verdict, 'Unreadable: the page shows its code.');
    }

    public function testAMoleculeIsASceneOrAFigure(): void
    {
        $segments = new TextSegments(Blocks::all());
        $step = new AnswerSceneOrFigure(new AnswerScene($segments), new AnswerFigure($segments));
        $trial = $this->trial("```scene\nsphere: O | size 1\n```");
        self::assertEquals(new CheckResult(Verdict::Ok, 'scene'), $step->run($trial, [], null));

        $trial->addTurn($this->answer("```svg\n<svg viewBox=\"0 0 10 10\"><circle cx=\"5\" cy=\"5\" r=\"2\"/></svg>\n```"));
        self::assertEquals(new CheckResult(Verdict::Ok, 'figure'), $step->run($trial, [], null));

        $trial->addTurn($this->answer('Un V de 104,5°.'));
        self::assertSame(Verdict::Wrong, $step->run($trial, [], null)->verdict);
    }

    private function trial(string $answer): Trial
    {
        $trial = new Trial(1, Uuid::v7(), sys_get_temp_dir(), 'ollama-1', 'fr', 'Europe/Paris');
        $trial->addTurn($this->answer($answer));

        return $trial;
    }

    private function answer(string $answer): TurnResult
    {
        return new TurnResult($answer, $answer, [], 0, null, 'answered', 1);
    }
}
