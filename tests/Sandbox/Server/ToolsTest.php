<?php

declare(strict_types=1);

namespace App\Tests\Sandbox\Server;

use App\Wikipedia\WikipediaCommandLine;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Filesystem\Filesystem;

/**
 * An ordinary Linux account: the shell and the tools the model already knows.
 */
#[Group('sandbox')]
final class ToolsTest extends SandboxTestCase
{
    public function testShellSyntaxWorks(): void
    {
        $result = $this->bash(<<<'BASH'
            for f in projet/*.txt; do printf '%s %s\n' "$(basename "$f")" "$(wc -l < "$f")"; done | sort -r > scratch/compte.txt
            cat <<EOF
            $(head -1 scratch/compte.txt) | $(grep -c 'ê' projet/a.txt)
            EOF
            BASH);

        self::assertSame("b.txt 1 | 1\n", $result['stdout']);
        self::assertSame("b.txt 1\na.txt 2\n", new Filesystem()->readFile($this->scratch.'/compte.txt'));
    }

    public function testAnOrdinaryLinuxAccount(): void
    {
        $result = $this->bash(implode('; ', [
            'whoami',
            'echo $HOME',
            'date +%Z',
            'printf "é" | wc -m',
            'python3 -c "print(sum(range(10)))"',
            'jq -n "[1,2] | add"',
            'sqlite3 :memory: "select 6*7"',
            'file projet/a.txt',
            'sed -E "s/(a)l/\1L/" projet/a.txt | head -1',
            'diff projet/a.txt projet/b.txt > /dev/null; echo $?',
        ]), ['timezone' => 'Europe/Paris']);

        self::assertSame("user\n/work\nCET\n1\n45\n3\n42\nprojet/a.txt: Unicode text, UTF-8 text\naLpha\n1\n", $result['stdout'], $result['stderr']);
    }

    /**
     * A NUL byte (a binary file read with cat, find -print0) could not be stored in the history: PostgreSQL refuses it
     * in text and jsonb. It reaches the harness as U+FFFD, like invalid UTF-8.
     */
    public function testANulByteComesOutAsAReplacementCharacter(): void
    {
        $result = $this->bash("printf 'a\\0b'; printf 'c\\0d' >&2");

        self::assertSame("a\u{FFFD}b", $result['stdout']);
        self::assertSame("c\u{FFFD}d", $result['stderr']);
    }

    public function testPdfTextIsReadable(): void
    {
        $this->fs->dumpFile($this->workspace.'/'.$this->root.'/pdfs/janvier.pdf', $this->pdf('Net a payer 1000'));
        $this->fs->dumpFile($this->workspace.'/'.$this->root.'/pdfs/fevrier.pdf', $this->pdf('Net a payer 2000'));

        $result = $this->bash('mkdir -p scratch/txt && for f in pdfs/*.pdf; do pdftotext -layout "$f" "scratch/txt/$(basename "$f" .pdf).txt"; done && grep -h "Net a payer" scratch/txt/*.txt | awk \'{ s += $NF } END { print s }\'');

        self::assertSame("3000\n", $result['stdout'], $result['stderr']);
    }

    /**
     * gVisor traps: a multi-stage pipe can overflow pids_limit, and a jail can leave a zombie each time until nothing
     * can fork any more (~50 commands).
     */
    public function testAHundredPipesInARow(): void
    {
        for ($i = 0; $i < 100; ++$i) {
            $result = $this->bash('seq 50 | sort -n -r | head -1');
            self::assertSame("50\n", $result['stdout'], \sprintf('Run %d: %s', $i, $result['stderr']));
        }
    }

    /**
     * How App\Attachment\PdfPages counts a joined PDF's pages: pdfinfo, in a jail of its own
     * (no session: the model's shell is left alone), on a path quoted as PdfPages quotes it.
     */
    public function testPdfPagesAreCountedOutsideTheSession(): void
    {
        $this->fs->dumpFile($this->scratch.'/exercices du cours.pdf', $this->pdf('Exercice', 3));

        $result = $this->bash("pdfinfo -- 'scratch/exercices du cours.pdf'", ['session' => false]);

        self::assertSame(0, $result['exit_code'], $result['stderr']);
        self::assertMatchesRegularExpression('/^Pages:\s+3$/m', $result['stdout']);
        self::assertNull($result['session']);
    }

    /**
     * A minimal PDF (one line in Helvetica on each page), with its computed xref table.
     */
    private function pdf(string $text, int $pages = 1): string
    {
        $content = 'BT /F1 18 Tf 20 100 Td ('.$text.') Tj ET';
        // 1 catalog, 2 pages, 3 content, 4 font, then one object per page.
        $kids = implode(' ', array_map(static fn (int $page): string => (4 + $page).' 0 R', range(1, $pages)));
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids ['.$kids.'] /Count '.$pages.' >>',
            '<< /Length '.\strlen($content)." >>\nstream\n".$content."\nendstream",
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
            ...array_fill(0, $pages, '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 300 144] /Contents 3 0 R /Resources << /Font << /F1 4 0 R >> >> >>'),
        ];
        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $i => $object) {
            $offsets[] = \strlen($pdf);
            $pdf .= ($i + 1)." 0 obj\n".$object."\nendobj\n";
        }
        $xref = \strlen($pdf);
        $pdf .= "xref\n0 ".(\count($objects) + 1)."\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= \sprintf("%010d 00000 n \n", $offset);
        }

        return $pdf."trailer\n<< /Size ".(\count($objects) + 1)." /Root 1 0 R >>\nstartxref\n".$xref."\n%%EOF\n";
    }

    /**
     * The harness only reads a call at the start of a line; anywhere else the
     * jail's own wikipedia says how to write it, and the article's file is read by its absolute path whatever the
     * session's directory (RunCommand sends `cat '/work/scratch/wikipedia/…'`).
     */
    public function testWikipediaElsewhereSaysHowToCallIt(): void
    {
        $result = $this->bash('cd scratch && wikipedia "Tour Eiffel"');

        self::assertSame(2, $result['exit_code']);
        self::assertSame(WikipediaCommandLine::USAGE, trim($result['stderr']), 'A marker the worker replaces in the turn\'s language.');

        new Filesystem()->dumpFile($this->scratch.'/wikipedia/Okapi.txt', "Okapi\nRayures sur les pattes.\n");
        $result = $this->bash("cat '/work/scratch/wikipedia/Okapi.txt' | grep -i rayures");
        self::assertSame("Rayures sur les pattes.\n", $result['stdout']);
    }
}
