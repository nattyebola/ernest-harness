<?php

declare(strict_types=1);

namespace App\Eval;

/**
 * What a check step concluded, with a short detail for the report (an amount found, a count): never the model's text.
 */
final readonly class CheckResult
{
    public function __construct(
        public Verdict $verdict,
        public string $detail = '',
    ) {
    }

    public static function of(bool $right, string $detail = ''): self
    {
        return new self($right ? Verdict::Ok : Verdict::Wrong, $detail);
    }
}
