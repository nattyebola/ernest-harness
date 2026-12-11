<?php

declare(strict_types=1);

namespace App\Tests\Wikipedia;

use App\Wikipedia\WikipediaCommandLine;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Only the start of a line is read, with a strict rule: anything else reaches the jail as typed, where
 * sandbox/bin/wikipedia explains the call.
 */
final class WikipediaCommandLineTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function calls(): iterable
    {
        yield 'double quotes' => ['wikipedia "Tour Eiffel"', 'Tour Eiffel', ''];
        yield 'single quotes' => ["wikipedia 'Tour Eiffel'", 'Tour Eiffel', ''];
        yield 'a bare word' => ['wikipedia Okapi', 'Okapi', ''];
        yield 'an apostrophe inside double quotes' => ['wikipedia "Arc de triomphe de l\'Étoile"', 'Arc de triomphe de l\'Étoile', ''];
        yield 'blanks around' => ["  wikipedia   \"Okapi\"  \n", 'Okapi', "  \n"];
        yield 'a pipe' => ['wikipedia "Tour Eiffel" | grep -i hauteur', 'Tour Eiffel', ' | grep -i hauteur'];
        yield 'a pipe without blank' => ['wikipedia Okapi|wc -l', 'Okapi', '|wc -l'];
        yield 'a redirection' => ['wikipedia Okapi > scratch/okapi.txt', 'Okapi', ' > scratch/okapi.txt'];
        yield 'another command after' => ['wikipedia Okapi; ls scratch', 'Okapi', '; ls scratch'];
        yield 'and' => ['wikipedia Okapi && wc -l scratch/wikipedia/Okapi.txt', 'Okapi', ' && wc -l scratch/wikipedia/Okapi.txt'];
        yield 'a new line' => ["wikipedia Okapi\nls", 'Okapi', "\nls"];
    }

    #[DataProvider('calls')]
    public function testACallAtTheStartIsRead(string $command, string $subject, string $rest): void
    {
        $line = WikipediaCommandLine::parse($command);

        self::assertNotNull($line);
        self::assertSame($subject, $line->subject);
        self::assertSame($rest, $line->rest);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function notCalls(): iterable
    {
        yield 'another command' => ['grep -i wikipedia notes.txt'];
        yield 'elsewhere in the line' => ['cd scratch && wikipedia Okapi'];
        yield 'in a substitution' => ['echo $(wikipedia Okapi)'];
        yield 'two words unquoted' => ['wikipedia Tour Eiffel'];
        yield 'no argument' => ['wikipedia'];
        yield 'an empty title' => ['wikipedia "  "'];
        yield 'a variable' => ['wikipedia "$SUJET"'];
        yield 'a substitution in the title' => ['wikipedia "$(cat secret)"'];
        yield 'a backquote' => ['wikipedia "`id`"'];
        yield 'a backslash' => ['wikipedia "Tour\" Eiffel"'];
        yield 'an unclosed quote' => ['wikipedia "Tour Eiffel'];
        yield 'a quote across lines' => ["wikipedia 'Tour\nEiffel'"];
        yield 'a longer command name' => ['wikipedia2 Okapi'];
        yield 'a redirection of stderr' => ['wikipedia Okapi 2>&1'];
    }

    #[DataProvider('notCalls')]
    public function testAnythingElseIsLeftToTheJail(string $command): void
    {
        self::assertNull(WikipediaCommandLine::parse($command));
    }

    public function testAloneMeansNothingButBlanksAfter(): void
    {
        self::assertTrue(WikipediaCommandLine::parse("wikipedia Okapi \n")?->alone());
        self::assertFalse(WikipediaCommandLine::parse('wikipedia Okapi | head')?->alone());
    }
}
