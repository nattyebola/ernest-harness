<?php

declare(strict_types=1);

namespace App\Tests\Chat\Guard;

use App\Attachment\Attachment;
use App\Chat\Guard\GuardedTurn;
use App\Chat\Guard\UngroundedAmounts;
use App\Chat\TurnMarker;
use App\Chat\TurnRetry;
use App\Model\ModelChoice;
use App\Tests\MockOllama;
use App\Tests\UsesConnectors;
use App\Workspace\Workspace;
use App\Workspace\WorkspaceScope;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Uid\Uuid;

final class UngroundedAmountsTest extends KernelTestCase
{
    use UsesConnectors;

    protected function tearDown(): void
    {
        self::getContainer()->get(ModelChoice::class)->reset();
        self::getContainer()->get(WorkspaceScope::class)->reset();
        MockOllama::reset();
        parent::tearDown();
    }

    /**
     * A real turn: a grep of the "Salaire brut" lines of two payslips, then an awk that computes.
     */
    private function conversation(string $toolOutput = "scratch/b/01.txt:8:Salaire brut     3 495.62\nscratch/b/02.txt:8:Salaire brut     4 211.07"): MessageBag
    {
        $grep = new ToolCall('0', 'run_command', ['command' => "grep -rn 'Salaire brut' scratch/b"]);
        $awk = new ToolCall('0', 'run_command', ['command' => 'awk \'/Salaire brut/ { gsub(/ /, ""); s += substr($0, index($0, "t") + 1) } END { print s }\' scratch/b/*']);

        return new MessageBag(
            Message::ofUser('Ancienne question, avec un montant donné par l\'utilisateur : 1 200,00 €'),
            Message::ofAssistant('Réponse précédente.'),
            Message::ofUser('Mon brut annuel ?'),
            Message::ofAssistant($grep),
            Message::ofToolCall($grep, $toolOutput),
            Message::ofAssistant($awk),
            // print without printf: gawk prints 6 significant digits (%.6g).
            Message::ofToolCall($awk, "7706.69\n[code de sortie 0]"),
        );
    }

    public function testAmountsShownByAToolAreGrounded(): void
    {
        self::assertSame([], UngroundedAmounts::in('Janvier : 3 495,62 €, février : 4 211,07 €, total 7 706,69 €.', $this->conversation(), 2));
        self::assertSame([], UngroundedAmounts::in('Total : 7 707 € environ.', $this->conversation(), 2), 'Rounded to the euro.');
        self::assertSame([], UngroundedAmounts::in('Comme vous l\'aviez dit, 1 200,00 €.', $this->conversation(), 2), 'Given by the user.');
    }

    /**
     * Real case: "36 220,03 € (10 mois) × 1,2 = 43 464,04 €", added up and extrapolated mentally.
     */
    public function testAmountsWorkedOutByHandAreFlagged(): void
    {
        self::assertSame(
            ['9 248,03', '46 240,15'],
            UngroundedAmounts::in('Sur 2 mois : 9 248,03 € ; extrapolé sur 12 mois en 2026 : 46 240,15 €.', $this->conversation(), 2),
            'Years, months and small integers are not amounts.',
        );
    }

    public function testAGrepCutByAThousandsSpaceIsNotEnoughToGroundTheWholeAmount(): void
    {
        // The model read "495.62" ($NF) and presents it as the gross: it does not appear as such, 3 495.62 does.
        self::assertSame(['495,62'], UngroundedAmounts::in('Brut de janvier : 495,62 €.', $this->conversation('Salaire brut     3 495.62'), 2));
    }

    public function testAnAnswerWithoutAnyToolInTheTurnIsNotChecked(): void
    {
        $chat = new MessageBag(Message::ofUser('Un SMIC brut, c\'est combien ?'), Message::ofAssistant('Environ 1 801,80 €.'));

        self::assertSame([], UngroundedAmounts::in('Environ 1 801,80 €.', $chat, 0));
    }

    public function testTheRetryIsMarkedAndNeverCountsAsASource(): void
    {
        $refusal = self::getContainer()->get(UngroundedAmounts::class)->check(new GuardedTurn('46 240,15 €', $this->conversation(), 2));
        self::assertNotNull($refusal);
        self::assertSame(['46 240,15'], $refusal->details);
        $retry = new TurnRetry(UngroundedAmounts::NAME)->message($refusal->prompt);

        self::assertSame(UngroundedAmounts::NAME, TurnRetry::guardOf($retry), 'Shown as a note in the thread.');
        self::assertNull(TurnRetry::guardOf(Message::ofUser('46 240,15')));
        $conversation = $this->conversation()->with($retry);
        self::assertSame(['46 240,15'], UngroundedAmounts::in('46 240,15 €', $conversation, 2), 'The retry prompt quotes the amount: it must not vouch for it.');
    }

    /** A real turn: an `ls`, then a map of Columbus' voyage whose coordinates were sent back for awk. */
    public function testAMapsCoordinatesAreNotAmounts(): void
    {
        $guard = self::getContainer()->get(UngroundedAmounts::class);
        $map = "```map\npoint: Las Palmas (28.12, -15.43)\narrow: Palos (37.23, -6.89), Las Palmas\n```";

        self::assertNull($guard->check(new GuardedTurn("Le voyage :\n\n".$map, $this->conversation(), 2)));
        $refusal = $guard->check(new GuardedTurn($map."\n\nIl coûta 46 240,15 €.", $this->conversation(), 2));
        self::assertSame(['46 240,15'], $refusal?->details, 'The text around the map is still checked.');
    }

    public function testASceneSPositionsAndSizesAreNotAmounts(): void
    {
        $guard = self::getContainer()->get(UngroundedAmounts::class);
        $scene = "```scene\nsphere: Terre | size 2.75 | tilt 23.44\nsphere: Lune | size 0.68 | orbit Terre 6.25 | period 12.5\n```";

        self::assertNull($guard->check(new GuardedTurn("La Lune :\n\n".$scene, $this->conversation(), 2)));
        $refusal = $guard->check(new GuardedTurn($scene."\n\nElle est à 384 399,5 km.", $this->conversation(), 2));
        self::assertSame(['384 399,5'], $refusal?->details, 'The text around the scene is still checked.');
    }

    /** A real turn: a file written by a command, then a figure whose viewBox was sent back for awk. */
    public function testAFigureSCoordinatesAreNotAmountsButItsLabelsAre(): void
    {
        $guard = self::getContainer()->get(UngroundedAmounts::class);
        $figure = <<<'MD'
            ```svg
            <svg viewBox="0 200 200" xmlns="http://www.w3.org/2000/svg">
              <style>text { opacity: 0.75 }</style>
              <!-- 12.50 from the edge -->
              <path d="M 10 100 200 L 12.25 80.50"/><text x="10.25">10</text><text x="60.25">200</text>
              <text x="5" y="20">%s</text>
            </svg>
            ```
            MD;

        self::assertNull($guard->check(new GuardedTurn(\sprintf($figure, 'Carré'), $this->conversation(), 2)));
        self::assertNull($guard->check(new GuardedTurn(\sprintf($figure, '3 495,62 €'), $this->conversation(), 2)), 'A label a tool showed.');
        $label = $guard->check(new GuardedTurn(\sprintf($figure, '46 240,15 €'), $this->conversation(), 2));
        self::assertSame(['46 240,15'], $label?->details, 'A label is read by the user: checked.');
        $around = $guard->check(new GuardedTurn(\sprintf($figure, 'Carré')."\n\nIl coûta 46 240,15 €.", $this->conversation(), 2));
        self::assertSame(['46 240,15'], $around?->details, 'The text around the figure is still checked.');
    }

    /**
     * A real turn: "3 412 m" read on the photo of a document, after an `ls`. No tool can show it: the guard
     * leaves the turn alone while the model sees a photo or a PDF, and checks it again for a model that only gets the
     * file's name.
     */
    public function testAmountsAreNotCheckedWhileTheModelSeesAPhotoOrAPdf(): void
    {
        MockOllama::$openRouterModels = [...MockOllama::OPEN_ROUTER_MODELS, [
            'id' => 'example/eyes', 'name' => 'Example: Eyes', 'created' => 1795000000, 'context_length' => 200000,
            'architecture' => ['input_modalities' => ['text', 'image'], 'output_modalities' => ['text']],
            'pricing' => ['prompt' => '0.000001', 'completion' => '0.000005'],
            'supported_parameters' => ['tools'],
        ]];
        $id = Uuid::v7();
        self::getContainer()->get(WorkspaceScope::class)->enter(null, $id);
        $photo = self::getContainer()->get(Workspace::class)->conversationDirectoryOf(null, $id).'/lecon.jpg';
        $filesystem = new Filesystem();
        $filesystem->dumpFile($photo, 'photo');
        $ls = new ToolCall('0', 'run_command', ['command' => 'ls scratch']);
        $conversation = new MessageBag(
            TurnMarker::question('Combien mesure le mont Brumaral ?', '0193d1a0-0000-7000-8000-000000000001', null, [new Attachment('scratch/lecon.jpg', 'image/jpeg', hash('sha256', 'photo'))]),
            Message::ofAssistant($ls),
            Message::ofToolCall($ls, 'lecon.jpg'),
        );
        $guard = self::getContainer()->get(UngroundedAmounts::class);
        $choice = self::getContainer()->get(ModelChoice::class);

        $choice->choose(self::openRouter('example/eyes', ['example-cloud']));
        $turn = new GuardedTurn('Il mesure 3 412 mètres.', $conversation, 0);
        self::assertNull($guard->check($turn));

        $choice->choose(self::openRouter('example/small-coder', ['example-cloud']));
        // clone: PHPStan would take the first call's result for this one.
        self::assertSame(['3 412'], $guard->check(clone $turn)?->details);

        // The photo changed since (the model wrote over it): no longer sent, so checked again.
        $choice->choose(self::openRouter('example/eyes', ['example-cloud']));
        $filesystem->dumpFile($photo, 'autre photo');
        $changed = $guard->check(new GuardedTurn('Il mesure 3 412 mètres.', $conversation, 0));
        self::assertNotNull($changed);
        self::assertSame(['3 412'], $changed->details);
    }
}
