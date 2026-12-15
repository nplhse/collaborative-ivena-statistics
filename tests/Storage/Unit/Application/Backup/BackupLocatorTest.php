<?php

declare(strict_types=1);

namespace App\Tests\Storage\Unit\Application\Backup;

use App\Storage\Application\Backup\BackupFailed;
use App\Storage\Application\Backup\BackupLocator;
use App\Tests\Support\Storage\StorageFixtureDirectory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BackupLocatorTest extends TestCase
{
    private StorageFixtureDirectory $fixture;

    #[\Override]
    protected function setUp(): void
    {
        $this->fixture = new StorageFixtureDirectory();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->fixture->remove();
    }

    public function testListsCompleteBackupsNewestFirst(): void
    {
        $this->fixture->file('backups/ivena-stats-full-20261101T010000Z/manifest.json', 2);
        $this->fixture->file('backups/ivena-stats-full-20261120T010000Z/manifest.json', 2);
        $this->fixture->file('backups/ivena-stats-full-20261110T010000Z/manifest.json', 2);
        $this->fixture->file('backups/.ivena-stats-full-20261121T010000Z.partial/manifest.json', 2);
        $this->fixture->file('backups/ivena-stats-full-20261122T010000Z/database.dump', 2);
        $this->fixture->file('backups/ivena-stats-db-20261123-010000.dump', 2);

        $backups = $this->locator()->all();

        self::assertSame([
            $this->fixture->path.'/backups/ivena-stats-full-20261120T010000Z',
            $this->fixture->path.'/backups/ivena-stats-full-20261110T010000Z',
            $this->fixture->path.'/backups/ivena-stats-full-20261101T010000Z',
        ], $backups);
    }

    /**
     * @return iterable<string, array{?string, string}>
     */
    public static function references(): iterable
    {
        yield 'nothing resolves the newest' => [null, 'backups/ivena-stats-full-20261120T010000Z'];
        yield 'a name in the backup directory' => ['ivena-stats-full-20261101T010000Z', 'backups/ivena-stats-full-20261101T010000Z'];
        yield 'a relative path' => ['elsewhere/copy', 'elsewhere/copy'];
    }

    #[DataProvider('references')]
    public function testResolvesTheNewestANameOrAPath(?string $reference, string $expected): void
    {
        $this->fixture->file('backups/ivena-stats-full-20261101T010000Z/manifest.json', 2);
        $this->fixture->file('backups/ivena-stats-full-20261120T010000Z/manifest.json', 2);
        $this->fixture->file('elsewhere/copy/manifest.json', 2);

        $resolved = $this->locator()->resolve($reference);

        self::assertSame($this->fixture->path.'/'.$expected, $resolved);
    }

    public function testResolvesAnAbsolutePathWithATrailingSlash(): void
    {
        $this->fixture->file('elsewhere/copy/manifest.json', 2);

        $resolved = $this->locator()->resolve($this->fixture->path.'/elsewhere/copy/');

        self::assertSame($this->fixture->path.'/elsewhere/copy', $resolved);
    }

    public function testExplainsThatThereIsNoBackupToResolve(): void
    {
        $this->expectException(BackupFailed::class);
        $this->expectExceptionMessageIsOrContains(sprintf('There is no complete backup in %s/backups.', $this->fixture->path));

        $this->locator()->resolve(null);
    }

    public function testExplainsThatTheNamedBackupDoesNotExist(): void
    {
        $this->expectException(BackupFailed::class);
        $this->expectExceptionMessageIsOrContains('The backup ivena-stats-full-x does not exist.');

        $this->locator()->resolve('ivena-stats-full-x');
    }

    private function locator(): BackupLocator
    {
        return new BackupLocator('backups', $this->fixture->path);
    }
}
