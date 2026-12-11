<?php

declare(strict_types=1);

namespace App\Eval;

/**
 * Numbers as a model writes them in an answer: "39 602,56", "39602.56", "39.602,56", narrow no-break spaces included
 * (rules kept stable so that results stay comparable from one series to the next).
 */
final class Amounts
{
    private const string NUMBER = '/\d{1,3}(?:[ \x{00A0}\x{202F}.,]\d{3})+(?:[.,]\d{1,2})?|\d+(?:[.,]\d{1,2})?/u';

    /**
     * @return list<float>
     */
    public static function in(string $text): array
    {
        preg_match_all(self::NUMBER, $text, $matches);

        return array_map(static function (string $written): float {
            $digits = preg_replace('/\D/', '', $written) ?? '';
            // Up to two digits after the last "." or ",": decimals; three are a thousands group.
            if (1 === preg_match('/[.,](\d{1,2})$/', $written, $decimals)) {
                return (float) (substr($digits, 0, -\strlen($decimals[1])).'.'.$decimals[1]);
            }

            return (float) $digits;
        }, $matches[0]);
    }

    /**
     * The expected amount against the numbers of an answer: OK when it is there (within $tolerance); EXTRA, which
     * passes too, when another number of the same scale (0.9 to 1.1 times) stands next to it (a variant the model
     * gives as well); WRONG when it is absent. Smaller or larger figures (monthly amounts, cumulative totals) stay out
     * of it.
     */
    public static function check(string $text, float $expected, float $tolerance): CheckResult
    {
        $values = self::in($text);
        if ([] === $values) {
            return new CheckResult(Verdict::Wrong, 'no number');
        }
        usort($values, static fn (float $a, float $b): int => abs($a - $expected) <=> abs($b - $expected));
        $closest = $values[0];
        $detail = \sprintf('expected %.2f, found %.2f', $expected, $closest);
        if (abs($closest - $expected) > $tolerance) {
            return new CheckResult(Verdict::Wrong, $detail);
        }
        foreach ($values as $value) {
            if ($value >= 0.9 * $expected && $value <= 1.1 * $expected && abs($value - $expected) > $tolerance) {
                return new CheckResult(Verdict::Extra, $detail.\sprintf(', also %.2f', $value));
            }
        }

        return new CheckResult(Verdict::Ok, $detail);
    }
}
