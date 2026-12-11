<?php

declare(strict_types=1);

namespace App\Tests\Sandbox;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Finder;

/**
 * The sandbox server autoloads these files by hand, without Composer, in a minimal PHP image (no mbstring nor intl):
 * they may only depend on the language. Real bug: mb_strimwidth() → HTTP 500.
 *
 * Every PHP file under src/Sandbox/ (sub-namespaces included) and src/Workspace/Path* is checked, not only those
 * in use today: a class added there is autoloaded by sandbox/server.php as soon as it is referenced. Dependencies
 * are detected through `use` statements and fully qualified names; a same-namespace reference without either
 * (e.g. another App\Workspace class from PathGuard) is not detected.
 */
final class SandboxClassesArePureTest extends TestCase
{
    public function testLoadableFilesUseOnlyPlainPhp(): void
    {
        $project = \dirname(__DIR__, 2);
        $files = [];
        foreach (new Finder()->files()->in($project.'/src/Sandbox')->name('*.php') as $file) {
            $files[] = $file->getPathname();
        }
        foreach (new Finder()->files()->in($project.'/src/Workspace')->depth(0)->name('Path*.php') as $file) {
            $files[] = $file->getPathname();
        }
        self::assertGreaterThan(5, \count($files), 'Sandbox classes not found.');

        foreach ($files as $file) {
            $code = new Filesystem()->readFile($file);
            self::assertDoesNotMatchRegularExpression('/\bmb_[a-z_]+\(/', $code, $file.': mbstring is missing in the sandbox.');
            self::assertDoesNotMatchRegularExpression('/^use (Symfony|Doctrine|Psr)\\\\/m', $code, $file.': no Composer dependency in the sandbox.');
            self::assertDoesNotMatchRegularExpression('/^use App\\\\(?!Sandbox\\\\|Workspace\\\\Path)/m', $code, $file.': only classes the sandbox can load itself.');
            self::assertDoesNotMatchRegularExpression('/\\\\(Symfony|Doctrine|Psr)\\\\|\\\\App\\\\(?!Sandbox\\\\|Workspace\\\\Path)/', $code, $file.': no fully qualified dependency either.');
        }
    }

    public function testTheServerAutoloadsInsteadOfListingFiles(): void
    {
        $sandbox = \dirname(__DIR__, 2).'/sandbox';
        $autoload = new Filesystem()->readFile($sandbox.'/autoload.php');

        self::assertStringContainsString('spl_autoload_register(', $autoload);
        foreach (['server.php', 'watch.php'] as $script) {
            $code = new Filesystem()->readFile($sandbox.'/'.$script);
            self::assertStringContainsString("require __DIR__.'/autoload.php';", $code, $script);
            self::assertSame(1, substr_count($code, 'require '), $script.': a hand-written list of requires forgets new classes.');
        }
    }
}
