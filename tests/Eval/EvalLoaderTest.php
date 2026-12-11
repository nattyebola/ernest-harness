<?php

declare(strict_types=1);

namespace App\Tests\Eval;

use App\Eval\EvalFileError;
use App\Eval\EvalLoader;
use App\Tests\Isolation\TestFiles;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Eval files as their authors write them: Gherkin in French or English, phrases of the vocabulary (translations,
 * "evals" domain), checked before anything runs.
 */
final class EvalLoaderTest extends KernelTestCase
{
    private string $file;

    protected function setUp(): void
    {
        $this->file = TestFiles::directory().'/eval.feature';
    }

    public function testAFrenchFileWithBackgroundOutlineAndTextBlock(): void
    {
        $feature = $this->load(<<<'GHERKIN'
            # language: fr
            @essais:5
            Fonctionnalité: Fichiers
              Contexte:
                Étant donné le fichier "scratch/notes.txt" contenant :
                  """
                  un
                  deux
                  """

              Scénario: Compter
                Quand je demande "Combien de lignes dans scratch/notes.txt ?"
                Alors la réponse donne le nombre 2
                Et l’agent a lancé une commande contenant "wc"
                Et au plus 3 appels d'outils

              Plan du scénario: Chercher
                Quand je demande :
                  """
                  Le mot <mot> est-il dans notes.txt ?
                  """
                Alors la réponse contient "<réponse>"

                Exemples:
                  | mot  | réponse |
                  | un   | oui     |
                  | cinq | non     |
            GHERKIN);

        self::assertSame('fr', $feature->language);
        self::assertSame(5, $feature->runs, 'The runs tag in the file\'s language.');
        self::assertCount(3, $feature->scenarios, 'One scenario, plus one per example row.');
        $count = $feature->scenarios[0];
        self::assertSame(['file_containing', 'ask_inline', 'answer_number', 'command_containing', 'at_most_tool_calls'], array_map(static fn (\App\Eval\EvalStepCall $step): string => $step->key, $count->steps), 'The background runs first.');
        self::assertSame("un\ndeux", $count->steps[0]->text);
        self::assertSame(['path' => 'scratch/notes.txt'], $count->steps[0]->arguments);
        self::assertSame(['text' => 'wc'], $count->steps[3]->arguments, 'Typographic apostrophe accepted.');
        self::assertSame(['count' => '3'], $count->steps[4]->arguments);
        $search = $feature->scenarios[2];
        self::assertSame('Le mot cinq est-il dans notes.txt ?', $search->steps[1]->text, 'Outline values substituted.');
        self::assertSame(['text' => 'non'], $search->steps[2]->arguments);
    }

    public function testAnEnglishFile(): void
    {
        $feature = $this->load(<<<'GHERKIN'
            @runs:3
            Feature: Dates
              Scenario: Today
                When I ask "What day is it?"
                Then the agent ran no command
                And the harness did not retry the turn
            GHERKIN);

        self::assertSame('en', $feature->language);
        self::assertSame(3, $feature->runs);
        self::assertSame(['ask_inline', 'no_command', 'no_retry'], array_map(static fn (\App\Eval\EvalStepCall $step): string => $step->key, $feature->scenarios[0]->steps));
    }

    public function testUnknownPhrasesAreReportedWithTheirLineBeforeAnythingRuns(): void
    {
        try {
            $this->load(<<<'GHERKIN'
                # language: fr
                Fonctionnalité: Fautes
                  Scénario: Une phrase inconnue
                    Quand je demande "Bonjour"
                    Alors la réponse est polie
                GHERKIN);
            self::fail('Refused.');
        } catch (EvalFileError $e) {
            self::assertSame('line 5: unknown phrase "la réponse est polie"', $e->errors[0]);
            self::assertStringContainsString('la réponse contient "{text}"', $e->errors[1], 'The known phrases are listed.');
        }
    }

    private function load(string $gherkin): \App\Eval\EvalFeature
    {
        new Filesystem()->dumpFile($this->file, $gherkin."\n");

        return self::getContainer()->get(EvalLoader::class)->load($this->file);
    }
}
