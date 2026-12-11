<?php

declare(strict_types=1);

namespace App\Tests\Sandbox\Server;

use PHPUnit\Framework\Attributes\Group;

/**
 * The Python packages of the sandbox, used the way the model uses them: a script typed in the
 * terminal, its files left in scratch/. Each test also proves the jail lets them load (512 MB of address space per
 * process, OPENBLAS_NUM_THREADS=1, a writable MPLCONFIGDIR).
 */
#[Group('sandbox')]
final class PythonPackagesTest extends SandboxTestCase
{
    public function testEveryPackageImports(): void
    {
        $result = $this->bash('python3 -c "import numpy, pandas, matplotlib, openpyxl, pypdf, PIL, shapely, reportlab, bs4, chardet, dateutil, odf; print(\'ok\')"');

        self::assertSame("ok\n", $result['stdout'], $result['stderr']);
    }

    public function testAChartIsSavedAsAPicture(): void
    {
        $result = $this->bash(<<<'BASH'
            python3 - <<'EOF'
            import matplotlib.pyplot as plt
            hours = list(range(24))
            plt.plot(hours, [8 + h * 0.5 for h in hours])
            plt.xlabel('heure'); plt.ylabel('°C')
            plt.savefig('scratch/courbe.png')
            EOF
            file -b scratch/courbe.png
            BASH);

        self::assertStringStartsWith('PNG image data', $result['stdout'], $result['stderr']);
        self::assertSame('', $result['stderr'], 'No warning the model would take for a failure (fontconfig, font cache).');
        self::assertFileExists($this->scratch.'/courbe.png');
    }

    public function testASpreadsheetIsWrittenThenReadAgainInBothFormats(): void
    {
        $result = $this->bash(<<<'BASH'
            python3 - <<'EOF'
            import pandas as pd
            sales = pd.DataFrame({'stand': ['gâteaux', 'jeux'], 'total': [46.2, 16.5]})
            sales.to_excel('scratch/recettes.xlsx', index=False)
            sales.to_excel('scratch/recettes.ods', engine='odf', index=False)
            for name in ('recettes.xlsx', 'recettes.ods'):
                print(round(pd.read_excel('scratch/' + name)['total'].sum(), 2))
            EOF
            BASH);

        self::assertSame("62.7\n62.7\n", $result['stdout'], $result['stderr']);
    }

    public function testAPdfIsMadeThenReadByPdftotext(): void
    {
        $result = $this->bash(<<<'BASH'
            python3 - <<'EOF'
            from reportlab.pdfgen import canvas
            page = canvas.Canvas('scratch/fiche.pdf')
            page.drawString(72, 750, '7 x 8 = ...')
            page.save()
            EOF
            pdftotext scratch/fiche.pdf - | head -1
            BASH);

        self::assertSame("7 x 8 = ...\n", $result['stdout'], $result['stderr']);
    }
}
