<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Application\Repair;

use App\Import\Application\Repair\ImportSourceFileGate;
use App\Import\Application\Service\ImportFileStorage;
use App\Import\Domain\Enum\ImportSourceFileStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;

final class ImportSourceFileGateTest extends TestCase
{
    private string $projectDir;
    private string $importsBaseDir;
    private Filesystem $filesystem;
    private ImportSourceFileGate $gate;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir().'/import-gate-'.bin2hex(random_bytes(4));
        $this->importsBaseDir = Path::join($this->projectDir, 'var', 'imports');
        $this->filesystem = new Filesystem();
        $this->filesystem->mkdir($this->importsBaseDir, 0775);
        $this->gate = new ImportSourceFileGate(new ImportFileStorage(
            $this->projectDir,
            $this->importsBaseDir,
            $this->filesystem,
            new NullLogger(),
        ));
    }

    protected function tearDown(): void
    {
        $this->filesystem->remove($this->projectDir);

        parent::tearDown();
    }

    public function testReadyWhenFileExistsAndHasBytes(): void
    {
        $relative = 'var/imports/ready.csv';
        file_put_contents(Path::join($this->projectDir, $relative), "a;b\n1;2\n");

        $status = $this->gate->inspect($relative);

        self::assertSame(ImportSourceFileStatus::Ready, $status);
    }

    #[DataProvider('emptyPaths')]
    public function testEmptyPath(?string $path): void
    {
        $status = $this->gate->inspect($path);

        self::assertSame(ImportSourceFileStatus::EmptyPath, $status);
    }

    /**
     * @return iterable<string, array{?string}>
     */
    public static function emptyPaths(): iterable
    {
        yield 'null' => [null];
        yield 'empty string' => [''];
        yield 'only spaces' => ['   '];
    }

    public function testOutsideBase(): void
    {
        $status = $this->gate->inspect('/etc/passwd');

        self::assertSame(ImportSourceFileStatus::OutsideBase, $status);
    }

    public function testNotFound(): void
    {
        $status = $this->gate->inspect('var/imports/missing.csv');

        self::assertSame(ImportSourceFileStatus::NotFound, $status);
    }

    public function testEmptyFile(): void
    {
        $relative = 'var/imports/empty.csv';
        file_put_contents(Path::join($this->projectDir, $relative), '');

        $status = $this->gate->inspect($relative);

        self::assertSame(ImportSourceFileStatus::EmptyFile, $status);
    }

    public function testUnreadableFile(): void
    {
        $relative = 'var/imports/unreadable.csv';
        $absolute = Path::join($this->projectDir, $relative);
        file_put_contents($absolute, "a;b\n1;2\n");
        $this->makeUnreadable($absolute);

        $status = $this->gate->inspect($relative);

        self::assertSame(ImportSourceFileStatus::Unreadable, $status);
    }

    /**
     * Removing the file in tearDown needs only the permissions of its directory.
     */
    private function makeUnreadable(string $absolute): void
    {
        $previous = umask(0);
        chmod($absolute, 0000);
        umask($previous);

        if (is_readable($absolute)) {
            self::markTestSkipped('Process can still read chmod 000 files.');
        }
    }
}
