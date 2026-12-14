<?php

declare(strict_types=1);

namespace App\Tests\Storage\Integration\Infrastructure\Filesystem;

use App\Storage\Application\Layout\StorageLayout;
use App\Storage\Application\Scan\FileScan;
use App\Storage\Application\Scan\StoragePathClassifier;
use App\Storage\Domain\Enum\MeasurementItemFlag;
use App\Storage\Domain\Enum\MeasurementItemStatus;
use App\Storage\Domain\Enum\StorageCategory;
use App\Storage\Domain\Enum\StorageLocation;
use App\Storage\Domain\ValueObject\StorageMeasurementItem;
use App\Storage\Infrastructure\Filesystem\FilesystemStorageLayoutDetector;
use App\Storage\Infrastructure\Filesystem\FilesystemStorageScanner;
use App\Tests\Support\Storage\StorageFixtureDirectory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FilesystemStorageScannerTest extends TestCase
{
    private StorageFixtureDirectory $fixture;

    private FilesystemStorageScanner $scanner;

    protected function setUp(): void
    {
        $this->fixture = new StorageFixtureDirectory();
        $this->scanner = new FilesystemStorageScanner(new StoragePathClassifier());
    }

    protected function tearDown(): void
    {
        $this->fixture->remove();
    }

    public function testClassifiesAStandaloneProject(): void
    {
        $this->fixture->file('src/Kernel.php', 100);
        $this->fixture->file('vendor/pkg/lib.php', 7000);
        $this->fixture->file('var/cache/prod/container.php', 4000);
        $this->fixture->file('var/imports/2026/a.csv', 5000);
        $this->fixture->link('public/latest.csv', $this->fixture->path.'/var/imports/2026/a.csv');

        $scan = $this->scanner->scan(StorageLayout::standalone($this->fixture->path));

        self::assertTrue($scan->complete);
        self::assertSame([], $scan->failures);
        self::assertSame(
            $this->fixture->allocatedSum('var/imports', 'var/imports/2026', 'var/imports/2026/a.csv'),
            $this->item($scan, StorageLocation::Project, null, 'var_imports')->bytes,
        );
        self::assertSame(StorageCategory::Imports, $this->item($scan, StorageLocation::Project, null, 'var_imports')->category);
        self::assertSame(
            $this->fixture->allocatedSum('', 'src', 'src/Kernel.php', 'public'),
            $this->item($scan, StorageLocation::Project, null, 'source')->bytes,
            'the project directory itself and plain source files are source; the symlink is not counted',
        );
        self::assertSame(StorageCategory::Temporary, $this->item($scan, StorageLocation::Project, null, 'var_cache')->category);
        self::assertSame(array_sum(array_map(static fn (StorageMeasurementItem $item): int => (int) $item->bytes, $scan->items)), $scan->totalBytes());
        self::assertSame(14, $scan->entries, 'the project directory, 9 directories and 4 files; the symlink is no entry');
    }

    public function testADeployerLayoutIsScannedCompletely(): void
    {
        $this->deployment();

        $scan = $this->scanDeployment();

        self::assertTrue($scan->complete);
        self::assertSame([], $scan->failures);
    }

    /**
     * Every inode counts once, in the location listed first: shared, current release, previous releases, deploy root.
     *
     * @return iterable<string, array{StorageLocation, ?string, string, list<string>}>
     */
    public static function deployerSizes(): iterable
    {
        yield 'shared imports' => [StorageLocation::Shared, null, 'var_imports', ['shared/var/imports', 'shared/var/imports/a.csv']];
        yield 'current release vendor' => [StorageLocation::CurrentRelease, '11', 'vendor', ['releases/11/vendor', 'releases/11/vendor/pkg', 'releases/11/vendor/pkg/lib.php']];
        yield 'a file hardlinked between releases belongs to the current release only' => [StorageLocation::PreviousRelease, '10', 'vendor', ['releases/10/vendor', 'releases/10/vendor/pkg']];
        yield 'media left over in a previous release' => [StorageLocation::PreviousRelease, '10', 'media_uploads', ['releases/10/var/media', 'releases/10/var/media/old.jpg']];
        yield 'deploy metadata' => [StorageLocation::DeployRoot, null, 'deploy_metadata', ['.dep', '.dep/releases_log']];
        yield 'releases/ and shared/ are own locations, current and html are links' => [StorageLocation::DeployRoot, null, 'unclassified', ['', 'notes.txt']];
    }

    /**
     * @param list<string> $entries
     */
    #[DataProvider('deployerSizes')]
    public function testAttributesEveryInodeOnceInADeployerLayout(StorageLocation $location, ?string $detail, string $contributor, array $entries): void
    {
        $this->deployment();

        $scan = $this->scanDeployment();

        self::assertSame($this->fixture->allocatedSum(...$entries), $this->item($scan, $location, $detail, $contributor)->bytes);
    }

    /**
     * @return iterable<string, array{StorageLocation, ?string, string, list<MeasurementItemFlag>}>
     */
    public static function deployerFlags(): iterable
    {
        yield 'a shared path the release links to' => [StorageLocation::Shared, null, 'var_imports', []];
        yield 'a shared path no release links to' => [StorageLocation::Shared, null, 'shared_other', [MeasurementItemFlag::UnusedSharedPath]];
        yield 'media left over in a previous release' => [StorageLocation::PreviousRelease, '10', 'media_uploads', [MeasurementItemFlag::LeftoverInRelease]];
    }

    /**
     * @param list<MeasurementItemFlag> $expected
     */
    #[DataProvider('deployerFlags')]
    public function testFlagsSharedPathsAndLeftovers(StorageLocation $location, ?string $detail, string $contributor, array $expected): void
    {
        $this->deployment();

        $scan = $this->scanDeployment();

        self::assertSame($expected, $this->item($scan, $location, $detail, $contributor)->flags);
    }

    /**
     * @return iterable<string, array{StorageLocation, ?string, string, StorageCategory}>
     */
    public static function deployerCategories(): iterable
    {
        yield 'shared .env.local' => [StorageLocation::Shared, null, 'env_local', StorageCategory::Other];
        yield 'media left over in a previous release' => [StorageLocation::PreviousRelease, '10', 'media_uploads', StorageCategory::Media];
    }

    #[DataProvider('deployerCategories')]
    public function testClassifiesTheDeployerPaths(StorageLocation $location, ?string $detail, string $contributor, StorageCategory $expected): void
    {
        $this->deployment();

        $scan = $this->scanDeployment();

        self::assertSame($expected, $this->item($scan, $location, $detail, $contributor)->category);
    }

    public function testDoesNotFollowLinksFromTheReleaseIntoShared(): void
    {
        $this->deployment();

        $scan = $this->scanDeployment();

        self::assertNull($this->find($scan, StorageLocation::CurrentRelease, '11', 'var_imports'));
    }

    public function testMarksUnreadableDirectoriesAsIncomplete(): void
    {
        $this->skipAsRoot();
        $this->deployment();
        chmod($this->fixture->path.'/releases/10/var/cache', 0o000);

        $scan = $this->scanner->scan($this->layout());

        self::assertTrue($scan->complete);
        self::assertCount(1, $scan->failures);
        self::assertStringContainsString('releases/10/var/cache: directory cannot be listed', $scan->failures[0]);
        self::assertContains(MeasurementItemFlag::Incomplete, $this->item($scan, StorageLocation::PreviousRelease, '10', 'var_cache')->flags);
    }

    public function testMarksEntriesThatCannotBeReadAsIncomplete(): void
    {
        $this->skipAsRoot();
        $this->deployment();
        // Listable but not searchable: the names are visible, lstat() on them fails.
        chmod($this->fixture->path.'/releases/10/var/cache', 0o444);

        $scan = $this->scanner->scan($this->layout());

        self::assertTrue($scan->complete);
        self::assertCount(1, $scan->failures);
        self::assertStringContainsString('releases/10/var/cache/x: cannot be read', $scan->failures[0]);
        self::assertContains(MeasurementItemFlag::Incomplete, $this->item($scan, StorageLocation::PreviousRelease, '10', 'var_cache')->flags);
    }

    public function testAnUnreadableLocationMakesTheScanIncomplete(): void
    {
        $this->skipAsRoot();
        $this->deployment();
        chmod($this->fixture->path.'/releases/10', 0o000);

        $scan = $this->scanner->scan($this->layout());

        self::assertFalse($scan->complete);
        self::assertNull($scan->totalBytes());
        $failed = $this->item($scan, StorageLocation::PreviousRelease, '10', 'release');
        self::assertSame(MeasurementItemStatus::Failed, $failed->status);
        self::assertNull($failed->bytes);
    }

    public function testAMissingRootFails(): void
    {
        $scan = $this->scanner->scan(StorageLayout::standalone($this->fixture->path.'/missing'));

        self::assertFalse($scan->complete);
        self::assertSame(MeasurementItemStatus::Failed, $this->item($scan, StorageLocation::Project, null, 'project')->status);
        self::assertStringContainsString('not a readable directory', $scan->failures[0]);
    }

    private function scanDeployment(): FileScan
    {
        return $this->scanner->scan($this->layout());
    }

    private function layout(): StorageLayout
    {
        return new FilesystemStorageLayoutDetector($this->fixture->path.'/releases/11')->detect();
    }

    private function deployment(): void
    {
        $this->fixture->file('shared/var/imports/a.csv', 5000);
        $this->fixture->file('shared/var/media/img.jpg', 3000);
        $this->fixture->file('shared/.env.local', 10);
        $this->fixture->file('shared/old-stuff/file', 2000);

        $this->fixture->file('releases/11/src/Kernel.php', 100);
        $this->fixture->file('releases/11/vendor/pkg/lib.php', 7000);
        $this->fixture->file('releases/11/var/cache/c', 4000);
        $this->fixture->file('releases/11/var/log/l', 500);
        $this->fixture->link('releases/11/var/imports', '../../../shared/var/imports');
        $this->fixture->link('releases/11/var/media', '../../../shared/var/media');
        $this->fixture->link('releases/11/.env.local', '../../shared/.env.local');

        $this->fixture->file('releases/10/src/Kernel.php', 100);
        $this->fixture->hardlink('releases/10/vendor/pkg/lib.php', 'releases/11/vendor/pkg/lib.php');
        $this->fixture->file('releases/10/var/media/old.jpg', 6000);
        $this->fixture->file('releases/10/var/cache/x', 800);

        $this->fixture->file('.dep/releases_log', 200);
        $this->fixture->file('notes.txt', 300);
        $this->fixture->link('current', 'releases/11');
        $this->fixture->link('html', 'current/public');
    }

    private function item(FileScan $scan, StorageLocation $location, ?string $detail, string $contributor): StorageMeasurementItem
    {
        $item = $this->find($scan, $location, $detail, $contributor);
        self::assertNotNull($item, sprintf('No item %s/%s/%s', $location->value, $detail ?? '-', $contributor));

        return $item;
    }

    private function find(FileScan $scan, StorageLocation $location, ?string $detail, string $contributor): ?StorageMeasurementItem
    {
        foreach ($scan->items as $item) {
            if ($item->location === $location && $item->locationDetail === $detail && $item->contributor === $contributor) {
                return $item;
            }
        }

        return null;
    }

    private function skipAsRoot(): void
    {
        if (\function_exists('posix_getuid') && 0 === posix_getuid()) {
            self::markTestSkipped('Permissions are not enforced for root.');
        }
    }
}
