<?php

declare(strict_types=1);

namespace App\Tests\Terminal;

use App\Terminal\TerminalBlock;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TerminalBlockTest extends TestCase
{
    public function testTheFirstBashBlockIsTheCommandAndEndsTheTurn(): void
    {
        $text = "Je regarde le dossier.\n```shell\nls -la scratch/\ngrep -c 'x' notes.md\n```\nSortie imaginée : …\n```shell\nrm -rf scratch\n```";

        $block = TerminalBlock::find($text);

        self::assertNotNull($block);
        self::assertSame("ls -la scratch/\ngrep -c 'x' notes.md", $block->command);
        self::assertSame("Je regarde le dossier.\n```shell\nls -la scratch/\ngrep -c 'x' notes.md\n```", substr($text, 0, $block->end));
    }

    public function testQuotesHeredocsAndBackslashesStayAsTyped(): void
    {
        $command = "python3 - <<'EOF'\nimport re\nprint(re.sub(r\"\\s+\", \" \", \"a   b\"))\nEOF\nawk -F';' '{ s += \$2 } END { print s }' scratch/a.csv";

        self::assertSame($command, TerminalBlock::find("```shell\n".$command."\n```")?->command);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function notCommands(): iterable
    {
        yield 'shown, not run' => ["Pour info :\n```text\nrm -rf /\n```"];
        // An example written for the user is not run.
        yield 'a bash example' => ["Pour lister un dossier :\n```bash\nls -la\n```"];
        yield 'an sh example' => ["```sh\nrm -rf scratch\n```"];
        yield 'no language' => ["```\nls\n```"];
        yield 'another language' => ["```python\nprint(1)\n```"];
        yield 'not closed yet' => ["```shell\nls -la"];
        yield 'empty' => ["```shell\n\n```"];
        yield 'fence inside a line' => ['Tape ```shell ls``` pour voir.'];
    }

    #[DataProvider('notCommands')]
    public function testOnlyAClosedShellBlockIsACommand(string $text): void
    {
        self::assertNull(TerminalBlock::find($text));
    }
}
