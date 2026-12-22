<?php

declare(strict_types=1);

namespace App\Tests\Scene;

use App\Scene\Formula;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The formulas of a ```scene block, checked by the grammar the browser computes them with (assets/scene/formula.js).
 */
final class FormulaTest extends TestCase
{
    /** @return iterable<string, array{string, bool}> */
    public static function readable(): iterable
    {
        yield 'a number' => ['2.5', false];
        yield 'a negative number' => ['-0.61', false];
        yield 'a leading dot' => ['.5', false];
        yield 'pi' => ['pi/2', false];
        yield 'the time' => ['t', true];
        yield 'a crank, as Haiku wrote it' => ['1.5*cos(pi*t/3) + sqrt(16 - 2.25*(sin(pi*t/3))^2)', true];
        yield 'a function of two arguments' => ['max(1, 2*t)', true];
        yield 'a function inside a function of two arguments' => ['max(0, sin(t))', true];
        yield 'a power of a negative' => ['-2^2', false];
        yield 'upper case' => ['2*SIN(T)', true];
    }

    #[DataProvider('readable')]
    public function testAFormulaIsRead(string $text, bool $time): void
    {
        $reading = Formula::read($text);

        self::assertNotNull($reading, $text);
        self::assertSame($time, $reading->dependsOnTime);
    }

    /** @return iterable<string, array{string, ?float}> */
    public static function computed(): iterable
    {
        yield 'priorities' => ['1 + 2*3 - 8/4', 5.0];
        yield 'left to right' => ['8 - 3 - 2', 3.0];
        yield 'a power of a negative' => ['-2^2', -4.0];
        yield 'powers, right to left' => ['2^3^2', 512.0];
        yield 'functions' => ['max(1, sqrt(16)) + min(3, 2) - abs(-1) + cos(pi)', 4.0];
        yield 'a division by zero' => ['1/0', \INF];
        yield 'the time' => ['1 + t', null];
    }

    #[DataProvider('computed')]
    public function testAConstantFormulaIsComputed(string $text, ?float $value): void
    {
        self::assertSame($value, Formula::read($text)?->value);
    }

    /** @return iterable<string, array{string}> */
    public static function unreadable(): iterable
    {
        yield 'empty' => [''];
        yield 'an unknown name' => ['x + 1'];
        yield 'a function the browser lacks' => ['exp(t)'];
        yield 'an open parenthesis' => ['(1 + t'];
        yield 'two numbers side by side' => ['2 3'];
        yield 'an implicit product' => ['2t'];
        yield 'a function without parentheses' => ['sin t'];
        yield 'a trailing operator' => ['1 +'];
        yield 'code' => ['alert(1)'];
        yield 'too long' => [str_repeat('1+', 100).'1'];
        yield 'a number too large' => ['1'.str_repeat('0', 40).' * t'];
    }

    #[DataProvider('unreadable')]
    public function testAnythingElseIsRefused(string $text): void
    {
        self::assertNull(Formula::read($text), $text);
    }
}
