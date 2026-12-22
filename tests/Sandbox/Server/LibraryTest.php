<?php

declare(strict_types=1);

namespace App\Tests\Sandbox\Server;

use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Uid\Uuid;

/**
 * The reference documents as a command sees them: readable at /library, never writable, under their own name.
 */
#[Group('sandbox')]
final class LibraryTest extends SandboxTestCase
{
    private string $library;

    protected function setUp(): void
    {
        parent::setUp();
        // A trial's library: one folder per test, where "_library" would be shared by the parallel ones.
        $this->library = '_shared/conversations/'.Uuid::v4()->toRfc4122().'-library';
        $this->fs->dumpFile($this->workspace.'/'.$this->library.'/programmes/cycle-3.md', "fractions\n");
    }

    protected function tearDown(): void
    {
        if (isset($this->library)) {
            $this->fs->remove($this->workspace.'/'.$this->library);
        }
        parent::tearDown();
    }

    public function testTheDocumentsAreReadOnly(): void
    {
        $result = $this->bash('cat /library/admin/programmes/cycle-3.md; echo x > /library/admin/programmes/cycle-3.md; rm /library/admin/programmes/cycle-3.md; touch /library/ernest/x /library/x', ['library' => $this->library]);

        self::assertSame("fractions\n", $result['stdout']);
        self::assertSame(4, substr_count($result['stderr'], 'Read-only file system'), $result['stderr']);
        self::assertStringEqualsFile($this->workspace.'/'.$this->library.'/programmes/cycle-3.md', "fractions\n");
    }

    public function testADocumentAddedShowsInTheSameSession(): void
    {
        $options = ['library' => $this->library, 'session' => true];
        $this->bash('X=1', $options);
        $this->fs->dumpFile($this->workspace.'/'.$this->library.'/nouveau.md', "neuf\n");

        $result = $this->bash('echo $X; cat /library/admin/nouveau.md', $options);

        self::assertSame("1\nneuf\n", $result['stdout']);
        self::assertSame('continued', $result['session']);
    }

    public function testNoHostPathShowsAndNothingIsThereWithoutALibrary(): void
    {
        $output = $this->bash('cat /proc/self/mountinfo', ['library' => $this->library])['stdout'];
        self::assertStringNotContainsString('/workspace', $output);
        self::assertStringNotContainsString('/srv/library', $output);
        self::assertStringContainsString('/library/admin', $output);

        self::assertSame("ernest\n", $this->bash('ls /library')['stdout']);
    }

    public function testAnyOtherFolderIsRefused(): void
    {
        foreach ([$this->neighbour, '_library/../users', "_library\n", '/etc', '', ['_library']] as $library) {
            self::assertSame(400, $this->send('ls', ['library' => $library])->getStatusCode());
        }
    }
}
