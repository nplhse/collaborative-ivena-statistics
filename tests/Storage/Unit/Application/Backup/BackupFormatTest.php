<?php

declare(strict_types=1);

namespace App\Tests\Storage\Unit\Application\Backup;

use App\Storage\Application\Backup\BackupComponent;
use App\Storage\Application\Backup\BackupFormat;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BackupFormatTest extends TestCase
{
    /**
     * @return iterable<string, array{\DateTimeImmutable, string}>
     */
    public static function creationTimes(): iterable
    {
        yield 'UTC' => [new \DateTimeImmutable('2026-11-20 10:30:05', new \DateTimeZone('UTC')), 'ivena-stats-full-20261120T103005Z'];
        yield 'local time is converted to UTC' => [new \DateTimeImmutable('2026-11-20 11:30:05', new \DateTimeZone('Europe/Berlin')), 'ivena-stats-full-20261120T103005Z'];
    }

    #[DataProvider('creationTimes')]
    public function testNamesTheDirectoryWithTypeAndUtcTimestamp(\DateTimeImmutable $createdAt, string $expected): void
    {
        $name = BackupFormat::directoryName('full', $createdAt);

        self::assertSame($expected, $name);
    }

    public function testHidesTheUnfinishedDirectory(): void
    {
        $name = BackupFormat::partialDirectoryName('ivena-stats-full-20261120T103005Z');

        self::assertSame('.ivena-stats-full-20261120T103005Z.partial', $name);
    }

    public function testPlacesTheArchiveOfAComponentInTheFilesDirectory(): void
    {
        $path = BackupFormat::archivePath(BackupComponent::Media);

        self::assertSame('files/media.tar.gz', $path);
    }

    public function testPlacesTheChecksumListOfAComponentNextToItsArchive(): void
    {
        $path = BackupFormat::checksumListPath(BackupComponent::Media);

        self::assertSame('files/media.sha256', $path);
    }
}
