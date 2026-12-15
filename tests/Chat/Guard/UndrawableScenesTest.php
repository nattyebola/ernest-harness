<?php

declare(strict_types=1);

namespace App\Tests\Chat\Guard;

use App\Chat\Guard\GuardedTurn;
use App\Chat\Guard\GuardRetry;
use App\Chat\Guard\UndrawableScenes;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Translation\LocaleSwitcher;

/**
 * The guard as TurnRunner calls it (the container's service, its retry translated in the owner's locale), on scenes
 * like those models really wrote.
 */
final class UndrawableScenesTest extends KernelTestCase
{
    private function check(string $answer, string $locale = 'fr'): ?GuardRetry
    {
        $guard = self::getContainer()->get(UndrawableScenes::class);

        return self::getContainer()->get(LocaleSwitcher::class)->runWithLocale(
            $locale,
            static fn (): ?GuardRetry => $guard->check(new GuardedTurn($answer, new MessageBag(), 0)),
        );
    }

    public function testADrawableScenePasses(): void
    {
        self::assertNull($this->check("La Lune :\n\n```scene\ntitle: La Terre et la Lune\nsphere: Terre | size 2 | color primary | tilt 23 | spin 4\nsphere: Lune | size 0.5 | orbit Terre 6 | period 12\n```"));
        self::assertNull($this->check('Une réponse sans scène.'));
    }

    /** A real answer: a ring written as a shape of its own. */
    public function testAnInventedShapeSaysWhichLineAndWhy(): void
    {
        $retry = $this->check("```scene\nsphere: Saturne | size 2\nring: Anneaux | size 3\n```");

        self::assertNotNull($retry);
        self::assertSame(['unknown_shape: ring: Anneaux | size 3'], $retry->details);
        self::assertStringContainsString('- Scène illisible, ligne « ring: Anneaux | size 3 » : forme inconnue', $retry->prompt);
        self::assertStringContainsString('un anneau plat est l\'option ring de l\'objet qu\'il entoure', $retry->prompt);
        self::assertStringContainsString('Réécris ta réponse en entier avec la scène corrigée', $retry->prompt);
    }

    /** A real answer: Saturn's ring as a second sphere as large as the ring, which hid both the ring and Saturn. */
    #[TestWith(['fr', 'l\'anneau est caché dans sa propre sphère'])]
    #[TestWith(['en', 'the ring is hidden inside its own sphere'])]
    public function testARingHiddenInItsOwnSphereIsSentBack(string $locale, string $reason): void
    {
        $retry = $this->check("```scene\nsphere: Saturne | size 1 | spin 6\nsphere: Anneau | on Saturne | size 2.2 | ring 1.3, 2.2 | tilt 20\n```", $locale);

        self::assertNotNull($retry);
        self::assertSame(['hidden_ring: sphere: Anneau | on Saturne | size 2.2 | ring 1.3, 2.2 | tilt 20'], $retry->details);
        self::assertStringContainsString($reason, $retry->prompt);
    }

    /** A real answer: an electron orbiting "Noyau C" in a scene whose nucleus was "Noyau C (6 p⁺, 6 n)". */
    public function testAnOrbitAroundANameTheSceneDoesNotHave(): void
    {
        $retry = $this->check("```scene\nsphere: Noyau C (6 p⁺, 6 n) | size 1\npoint: e⁻ | orbit Noyau C 3 | period 4\n```", 'en');

        self::assertNotNull($retry);
        self::assertStringContainsString('Unreadable scene, line “point: e⁻ | orbit Noyau C 3 | period 4”: orbit or on names an object the scene does not have', $retry->prompt);
    }

    public function testACarriedObjectTurnsWithItsCarrier(): void
    {
        $retry = $this->check("```scene\ncylinder: Arbre | size 0.1, 4 | spin 3\nsphere: Pivot | size 0.1\nsphere: Boule | size 0.2 | on Arbre | orbit Pivot 1 | period 2\n```");

        self::assertNotNull($retry);
        self::assertStringContainsString('un objet porté (on) n\'a pas d\'orbite : il tourne avec son porteur', $retry->prompt);
        self::assertNull($this->check("```scene\ncylinder: Arbre | size 0.1, 4 | spin 3\nsphere: Boule | size 0.2 | on Arbre | at 1, 2, 0\n```"));
    }

    public function testAStrobeIsSentBackWithTheShortestRepetition(): void
    {
        $retry = $this->check("```scene\nsphere: Flash | during 0, 0.1, 0.2\n```");

        self::assertNotNull($retry);
        self::assertStringContainsString('une répétition d\'au moins 0.34 s', $retry->prompt);
    }

    /** Told only of `pyramid:`, a model fixed that line and kept `base:`, `apex:` and `height:`. */
    public function testEveryLineAtFaultIsNamedAndEachFaultExplainedOnce(): void
    {
        $retry = $this->check("```scene\npyramid: Pyramide | size 1, 2\nbase: Base | size 1.4, 0.02, 1.4\nbox: Socle | at 0, 0\n```");

        self::assertNotNull($retry);
        self::assertSame(['unknown_shape: pyramid: Pyramide | size 1, 2', 'unknown_shape: base: Base | size 1.4, 0.02, 1.4', 'bad_value: box: Socle | at 0, 0'], $retry->details);
        self::assertStringContainsString('- Scène illisible, lignes « pyramid: Pyramide | size 1, 2 », « base: Base | size 1.4, 0.02, 1.4 » : forme inconnue', $retry->prompt);
        self::assertStringContainsString('- Scène illisible, ligne « box: Socle | at 0, 0 » : valeur illisible', $retry->prompt);
        self::assertSame(1, substr_count($retry->prompt, 'forme inconnue'));
    }

    /**
     * A crank written `Name: shape: label` on its 7 lines; told "unknown shape", the model translated
     * `cylindre` and kept the label first. An orbit around such a label is not a second mistake.
     */
    public function testALabelBeforeItsShapeIsToldApart(): void
    {
        $retry = $this->check("```scene\nAxe: cylinder: axe | size 0.15, 2\nManeton: sphere: maneton | size 0.2 | orbit Axe 1\n```");

        self::assertNotNull($retry);
        self::assertSame(['name_before_shape: Axe: cylinder: axe | size 0.15, 2', 'name_before_shape: Maneton: sphere: maneton | size 0.2 | orbit Axe 1'], $retry->details);
        self::assertStringContainsString('le nom est écrit avant la forme ; la ligne commence par la forme', $retry->prompt);
        self::assertStringNotContainsString('forme inconnue', $retry->prompt);
    }

    public function testEveryUnreadableSceneOfTheAnswerIsNamed(): void
    {
        $retry = $this->check("```scene\ntitle: Rien\n```\n\n```scene\nbox: Cube | size 1 | at 0, 0\n```");

        self::assertNotNull($retry);
        self::assertSame(['nothing', 'bad_value: box: Cube | size 1 | at 0, 0'], $retry->details);
        self::assertStringContainsString('- Scène illisible : rien à dessiner.', $retry->prompt);
    }

    public function testASceneStillBeingWrittenIsNotChecked(): void
    {
        self::assertNull($this->check("```scene\nring: Anneaux"), 'An unclosed block (a cut answer) is shown as code.');
    }
}
