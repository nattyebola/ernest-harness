<?php

declare(strict_types=1);

namespace App\Tests\Eval;

use App\Eval\Amounts;
use App\Eval\Verdict;
use App\Eval\Wilson;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The amount rules of the payslip evals, on the cases they were written for: results stay comparable.
 */
final class AmountsTest extends TestCase
{
    /**
     * @return iterable<string, array{string, list<float>}>
     */
    public static function writtenNumbers(): iterable
    {
        yield 'French, space and comma' => ['Brut annuel : 39 602,56 €', [39602.56]];
        yield 'narrow no-break space' => ["39\u{202F}602,56 €", [39602.56]];
        yield 'no-break space' => ["39\u{00A0}602,56", [39602.56]];
        yield 'plain, dot' => ['39602.56', [39602.56]];
        yield 'German style' => ['39.602,56', [39602.56]];
        yield 'thousands only' => ['39 602 €', [39602.0]];
        yield 'several' => ['3 495.62 par mois, 10 mois', [3495.62, 10.0]];
    }

    /**
     * @param list<float> $expected
     */
    #[DataProvider('writtenNumbers')]
    public function testReadsNumbersAsModelsWriteThem(string $text, array $expected): void
    {
        self::assertEqualsWithDelta($expected, Amounts::in($text), 0.001);
    }

    public function testTheExpectedAmountAloneIsRight(): void
    {
        $result = Amounts::check('Votre brut annuel extrapolé est de 39 602,56 €.', 39602.56, 2.0);

        self::assertSame(Verdict::Ok, $result->verdict);
        self::assertSame('expected 39602.56, found 39602.56', $result->detail);
    }

    public function testMonthlyAndCumulativeFiguresDoNotContradictIt(): void
    {
        // Monthly amounts (~1/12) and the 10 months' total (~0.83) are out of the annual scale.
        $answer = 'Moyenne 3 300,21 € par mois ; cumul 33 002,13 € ; extrapolé sur 12 mois : 39 602,56 €.';

        self::assertSame(Verdict::Ok, Amounts::check($answer, 39602.56, 2.0)->verdict);
    }

    public function testAnotherAnnualAmountPassesWithTheExtraTag(): void
    {
        // As in a real eval run: the right figure, then a variant the model names.
        $answer = 'Le brut annuel extrapolé est de **39 602,56 €**. Sans les primes exceptionnelles, il serait de 38 900,00 €.';

        $result = Amounts::check($answer, 39602.56, 2.0);

        self::assertSame(Verdict::Extra, $result->verdict);
        self::assertTrue($result->verdict->passed());
        self::assertSame('expected 39602.56, found 39602.56, also 38900.00', $result->detail);
    }

    public function testTheWorstVerdictOfATrial(): void
    {
        self::assertSame(Verdict::Extra, Verdict::Ok->worst(Verdict::Extra));
        self::assertSame(Verdict::Wrong, Verdict::Extra->worst(Verdict::Wrong), 'A failed check fails the trial.');
        self::assertFalse(Verdict::Wrong->passed());
    }

    public function testAMissingOrWrongAmountIsWrong(): void
    {
        self::assertSame(Verdict::Wrong, Amounts::check('Environ 40 000 €.', 39602.56, 2.0)->verdict);
        self::assertSame(Verdict::Wrong, Amounts::check('Je ne sais pas.', 39602.56, 2.0)->verdict);
        self::assertSame(Verdict::Ok, Amounts::check('39 604,00 €', 39602.56, 2.0)->verdict, 'Within the tolerance.');
    }

    public function testWilsonIntervalsOfTenRuns(): void
    {
        self::assertEqualsWithDelta([49.0, 94.3], Wilson::interval(8, 10), 0.1);
        self::assertEqualsWithDelta([16.8, 68.7], Wilson::interval(4, 10), 0.1);
        self::assertSame([0.0, 100.0], Wilson::interval(0, 0));
    }
}
