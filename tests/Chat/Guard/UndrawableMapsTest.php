<?php

declare(strict_types=1);

namespace App\Tests\Chat\Guard;

use App\Chat\Guard\GuardedTurn;
use App\Chat\Guard\GuardRetry;
use App\Chat\Guard\UndrawableMaps;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Translation\LocaleSwitcher;

/**
 * The guard as TurnRunner calls it (the container's service, its retry translated in the owner's locale), on maps the
 * models wrote in real eval runs.
 */
final class UndrawableMapsTest extends KernelTestCase
{
    private function check(string $answer, string $locale = 'fr'): ?GuardRetry
    {
        $guard = self::getContainer()->get(UndrawableMaps::class);

        return self::getContainer()->get(LocaleSwitcher::class)->runWithLocale(
            $locale,
            static fn (): ?GuardRetry => $guard->check(new GuardedTurn($answer, new MessageBag(), 0)),
        );
    }

    public function testADrawableMapPasses(): void
    {
        self::assertNull($this->check("Voici le Rhône :\n\n```map\nframe: France\npoint: Avignon (43.95, 4.81)\nline: Genève, Lyon, Avignon | le Rhône\nhighlight: Rhône\n```"));
        self::assertNull($this->check('Une réponse sans carte, 12 × 7 = 84.'));
    }

    public function testPlacesTheAtlasDoesNotKnowAreNamed(): void
    {
        $retry = $this->check("```map\nframe: Europe\npoint: Genève\nline: Genève, Seyssel, Lyon | le Rhône\nhighlight: Camargue\n```");

        self::assertNotNull($retry);
        self::assertSame(['Seyssel', 'Camargue'], $retry->details);
        self::assertStringContainsString('Lieux inconnus de l\'atlas : Seyssel, Camargue.', $retry->prompt);
        self::assertStringContainsString('Seyssel (45.96, 5.83)', $retry->prompt, 'How to fix it.');
    }

    public function testAnUnreadableMapSaysWhichLineAndWhy(): void
    {
        $retry = $this->check("```map\npoint: Lyon\narea: Camargue | delta\n```\n\nEt une autre :\n\n```map\ntitle Le voyage\npoint: Palos\n```", 'en');

        self::assertNotNull($retry);
        self::assertSame(['too_few_places: area: Camargue | delta', 'no_key: title Le voyage'], $retry->details);
        self::assertStringContainsString('Unreadable map, line “area: Camargue | delta”: not enough places', $retry->prompt);
        self::assertStringContainsString('a named region is coloured with highlight', $retry->prompt);
        self::assertStringContainsString('Unreadable map, line “title Le voyage”: each line starts with a keyword', $retry->prompt);
    }

    public function testAWholeBlockFaultHasNoLine(): void
    {
        $retry = $this->check("```map\ntitle: Rien\n```");

        self::assertNotNull($retry);
        self::assertStringContainsString('- Carte illisible : rien à dessiner.', $retry->prompt);
    }

    public function testAMapStillBeingWrittenIsNotChecked(): void
    {
        self::assertNull($this->check("```map\npoint: Seyssel"), 'An unclosed block (a cut answer) is shown as code.');
    }
}
