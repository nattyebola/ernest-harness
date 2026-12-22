<?php

declare(strict_types=1);

namespace App\Scene;

/**
 * A number of a ```scene block written as a formula of the time `t` in seconds (docs/rendering.md): `2 + sin(t)`,
 * `1.5*cos(pi*t/3)`. Checked here (and computed when it is constant), computed in the browser by the same grammar
 * (assets/scene/formula.js), never by eval().
 *
 *     expression := term (("+" | "-") term)*
 *     term       := unary (("*" | "/") unary)*
 *     unary      := ("-" | "+") unary | power
 *     power      := primary ("^" unary)?
 *     primary    := number | "t" | "pi" | function "(" expression ("," expression)* ")" | "(" expression ")"
 *
 * Text from the model: read with preg_*, never u() (see AGENTS.md, "Symfony conventions").
 */
final class Formula
{
    public const int MAX_LENGTH = 200;

    /** The functions a formula may call, as Math names them in the browser; angles in radians. */
    public const array FUNCTIONS = ['sin', 'cos', 'tan', 'asin', 'acos', 'atan', 'sqrt', 'abs', 'min', 'max'];

    /** @var list<string> */
    private array $tokens;

    private int $position = 0;

    private bool $time = false;

    private function __construct(string $text)
    {
        preg_match_all('/\d+(?:\.\d+)?|\.\d+|[a-z_]+|[-+*\/^(),]|\S/i', $text, $matches);
        $this->tokens = $matches[0];
    }

    /**
     * What the formula is (constant or not, its value): null when the text is unreadable.
     */
    public static function read(string $text): ?FormulaReading
    {
        if (\strlen($text) > self::MAX_LENGTH || '' === trim($text)) {
            return null;
        }
        $formula = new self($text);
        try {
            $value = $formula->expression();
        } catch (\UnexpectedValueException) {
            return null;
        }
        if ($formula->position < \count($formula->tokens)) {
            return null;
        }

        return new FormulaReading($formula->time, $formula->time ? null : $value);
    }

    /** The value of what was read, at t = 0. */
    private function expression(): float
    {
        $value = $this->term();
        while (\in_array($this->peek(), ['+', '-'], true)) {
            $value = '+' === $this->take() ? $value + $this->term() : $value - $this->term();
        }

        return $value;
    }

    private function term(): float
    {
        $value = $this->unary();
        while (\in_array($this->peek(), ['*', '/'], true)) {
            $value = '*' === $this->take() ? $value * $this->unary() : fdiv($value, $this->unary());
        }

        return $value;
    }

    private function unary(): float
    {
        if (\in_array($this->peek(), ['+', '-'], true)) {
            return '-' === $this->take() ? -$this->unary() : $this->unary();
        }
        $value = $this->primary();
        if ('^' === $this->peek()) {
            ++$this->position;

            return fpow($value, $this->unary());
        }

        return $value;
    }

    private function primary(): float
    {
        $token = $this->take();
        if (1 === preg_match('/^(\d|\.\d)/', $token)) {
            // A huge literal becomes Infinity in the browser: the scene would have no size to frame.
            if ((float) $token > SceneRequest::MAX_NUMBER) {
                throw new \UnexpectedValueException($token);
            }

            return (float) $token;
        }
        if ('(' === $token) {
            $value = $this->expression();
            $this->expect(')');

            return $value;
        }
        $name = strtolower($token);
        if ('t' === $name) {
            $this->time = true;

            return 0.0;
        }
        if ('pi' === $name) {
            return \M_PI;
        }
        if (!\in_array($name, self::FUNCTIONS, true)) {
            throw new \UnexpectedValueException($token);
        }
        $this->expect('(');
        $arguments = [$this->expression()];
        while (',' === $this->peek()) {
            ++$this->position;
            $arguments[] = $this->expression();
        }
        $this->expect(')');

        // Like Math in the browser, a function of one number ignores the others.
        return match ($name) {
            'sin' => sin($arguments[0]),
            'cos' => cos($arguments[0]),
            'tan' => tan($arguments[0]),
            'asin' => asin($arguments[0]),
            'acos' => acos($arguments[0]),
            'atan' => atan($arguments[0]),
            'sqrt' => sqrt($arguments[0]),
            'abs' => abs($arguments[0]),
            'min' => min($arguments),
            'max' => max($arguments),
        };
    }

    private function peek(): ?string
    {
        return $this->tokens[$this->position] ?? null;
    }

    private function take(): string
    {
        $token = $this->peek() ?? throw new \UnexpectedValueException('end');
        ++$this->position;

        return $token;
    }

    private function expect(string $token): void
    {
        if ($this->take() !== $token) {
            throw new \UnexpectedValueException($token);
        }
    }
}
