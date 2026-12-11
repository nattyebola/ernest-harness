<?php

declare(strict_types=1);

namespace App\Scene;

/**
 * A number of a ```scene block written as a formula of the time `t` in seconds (docs/rendering.md): `2 + sin(t)`,
 * `1.5*cos(pi*t/3)`. Checked here, computed in the browser by the same grammar (assets/scene/formula.js), never by
 * eval().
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
     * Whether the text is a formula, and whether it depends on the time: null when it is unreadable.
     */
    public static function read(string $text): ?FormulaReading
    {
        if (\strlen($text) > self::MAX_LENGTH || '' === trim($text)) {
            return null;
        }
        $formula = new self($text);
        try {
            $formula->expression();
        } catch (\UnexpectedValueException) {
            return null;
        }
        if ($formula->position < \count($formula->tokens)) {
            return null;
        }

        return new FormulaReading($formula->time);
    }

    private function expression(): void
    {
        $this->term();
        while (\in_array($this->peek(), ['+', '-'], true)) {
            ++$this->position;
            $this->term();
        }
    }

    private function term(): void
    {
        $this->unary();
        while (\in_array($this->peek(), ['*', '/'], true)) {
            ++$this->position;
            $this->unary();
        }
    }

    private function unary(): void
    {
        if (\in_array($this->peek(), ['+', '-'], true)) {
            ++$this->position;
            $this->unary();

            return;
        }
        $this->primary();
        if ('^' === $this->peek()) {
            ++$this->position;
            $this->unary();
        }
    }

    private function primary(): void
    {
        $token = $this->take();
        if (1 === preg_match('/^(\d|\.\d)/', $token)) {
            // A huge literal becomes Infinity in the browser: the scene would have no size to frame.
            if ((float) $token > SceneRequest::MAX_NUMBER) {
                throw new \UnexpectedValueException($token);
            }

            return;
        }
        if ('(' === $token) {
            $this->expression();
            $this->expect(')');

            return;
        }
        $name = strtolower($token);
        if ('t' === $name) {
            $this->time = true;

            return;
        }
        if ('pi' === $name) {
            return;
        }
        if (!\in_array($name, self::FUNCTIONS, true)) {
            throw new \UnexpectedValueException($token);
        }
        $this->expect('(');
        $this->expression();
        while (',' === $this->peek()) {
            ++$this->position;
            $this->expression();
        }
        $this->expect(')');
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
