<?php

declare(strict_types=1);

namespace App\Tests\Storage\Unit\Application\Measurement;

use App\Storage\Application\Capacity\BudgetCapacityProvider;
use App\Storage\Application\Capacity\CapacityResolver;
use App\Storage\Application\Capacity\FilesystemCapacityProvider;
use App\Storage\Application\Capacity\FilesystemSpace;
use App\Storage\Application\Contract\DatabaseSizeReaderInterface;
use App\Storage\Application\Contract\FileStorageScannerInterface;
use App\Storage\Application\Contract\FilesystemSpaceReaderInterface;
use App\Storage\Application\Contract\StorageLayoutDetectorInterface;
use App\Storage\Application\Layout\StorageLayout;
use App\Storage\Application\Measurement\StorageAnalyzer;
use App\Storage\Application\Scan\FileScan;
use App\Storage\Application\StorageSettings;
use App\Storage\Domain\Enum\CapacityLevel;
use App\Storage\Domain\Enum\CapacitySource;
use App\Storage\Domain\Enum\MeasurementItemStatus;
use App\Storage\Domain\Enum\MeasurementMode;
use App\Storage\Domain\Enum\StorageCategory;
use App\Storage\Domain\Enum\StorageLocation;
use App\Storage\Domain\ValueObject\StorageMeasurementItem;
use App\Tests\Support\DateTime\ClockDurationClock;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\ErrorHandler\BufferingLogger;

final class StorageAnalyzerTest extends TestCase
{
    public function testAddsTheFilesAndTheDatabaseToTheTotal(): void
    {
        $analyzer = $this->analyzer(budget: 5000);

        $analysis = $analyzer->analyze();

        self::assertTrue($analysis->isComplete());
        self::assertSame(4000, $analysis->measurement->getUsedBytes(), '2500 + 500 files + 1000 database');
        self::assertSame(1000, $analysis->measurement->getDatabaseBytes());
        self::assertSame(12, $analysis->scannedEntries);
        self::assertSame([], $analysis->failures);
    }

    public function testComparesTheTotalWithTheBudget(): void
    {
        $analyzer = $this->analyzer(budget: 5000);

        $measurement = $analyzer->analyze()->measurement;

        self::assertSame(CapacitySource::Budget, $measurement->getCapacitySource());
        self::assertSame(5000, $measurement->getCapacityBytes());
        self::assertSame(5000, $measurement->getBudgetBytes());
        self::assertSame(CapacityLevel::Notice, $measurement->getLevel(), '4000 of 5000 bytes are 80 %');
    }

    public function testRecordsTheFilesystemSpaceAndTheMode(): void
    {
        $analyzer = $this->analyzer(budget: 5000);

        $measurement = $analyzer->analyze()->measurement;

        self::assertSame(100_000, $measurement->getFilesystemTotalBytes());
        self::assertSame(30_000, $measurement->getFilesystemFreeBytes());
        self::assertSame(MeasurementMode::Standalone, $measurement->getMode());
    }

    public function testTheMeasurementDayIsTheDayInBerlin(): void
    {
        $analyzer = $this->analyzer(budget: 5000);

        $measurement = $analyzer->analyze()->measurement;

        self::assertSame('2026-10-26', $measurement->getMeasuredOn()->format('Y-m-d'), '23:30 UTC is 00:30 in Berlin');
    }

    public function testAppendsTheDatabaseAsAnItem(): void
    {
        $analyzer = $this->analyzer(budget: 5000);

        $items = $analyzer->analyze()->measurement->getItems();

        self::assertCount(3, $items);
        self::assertEquals(new StorageMeasurementItem(StorageLocation::Database, StorageCategory::Database, 'database', 1000), $items[2]);
    }

    public function testComparesTheFilesystemUsageWhenConfigured(): void
    {
        $analyzer = $this->analyzer(budget: 5000, source: 'filesystem');

        $measurement = $analyzer->analyze()->measurement;

        self::assertSame(CapacitySource::Filesystem, $measurement->getCapacitySource());
        self::assertSame(100_000, $measurement->getCapacityBytes());
        self::assertSame(CapacityLevel::Normal, $measurement->getLevel(), '70 % of the filesystem is in use');
        self::assertSame(4000, $measurement->getUsedBytes());
    }

    public function testRecordsAFailedDatabaseWithoutTotal(): void
    {
        $logger = new BufferingLogger();
        $analyzer = $this->analyzer(budget: 5000, source: 'filesystem', databaseFails: true, logger: $logger);

        $analysis = $analyzer->analyze();

        $measurement = $analysis->measurement;
        self::assertFalse($analysis->isComplete());
        self::assertNull($measurement->getUsedBytes());
        self::assertNull($measurement->getDatabaseBytes());
        self::assertSame(CapacityLevel::Unknown, $measurement->getLevel(), 'no level without a total, even for the filesystem');
        self::assertSame(MeasurementItemStatus::Failed, $measurement->getItems()[2]->status);
        self::assertSame(['database: connection refused'], $analysis->failures);
        self::assertSame('warning', $logger->cleanLogs()[0][0]);
    }

    public function testAnIncompleteScanHasNoTotal(): void
    {
        $logger = new BufferingLogger();
        $analyzer = $this->analyzer(budget: 5000, complete: false, logger: $logger);

        $analysis = $analyzer->analyze();

        self::assertNull($analysis->measurement->getUsedBytes());
        self::assertSame(CapacityLevel::Unknown, $analysis->measurement->getLevel());
        self::assertSame(CapacitySource::Budget, $analysis->measurement->getCapacitySource());
        self::assertSame(['/app/releases/10: not a readable directory'], $analysis->failures);
        self::assertStringContainsString('could not read {count} path(s)', $logger->cleanLogs()[0][1]);
    }

    public function testWithoutReferenceTheLevelIsUnknown(): void
    {
        $analyzer = $this->analyzer(budget: 0, filesystem: false);

        $measurement = $analyzer->analyze()->measurement;

        self::assertSame(CapacitySource::None, $measurement->getCapacitySource());
        self::assertNull($measurement->getCapacityBytes());
        self::assertNull($measurement->getBudgetBytes());
        self::assertNull($measurement->getFilesystemTotalBytes());
        self::assertSame(CapacityLevel::Unknown, $measurement->getLevel());
        self::assertSame(4000, $measurement->getUsedBytes());
    }

    public function testRecordsHowLongTheMeasurementTook(): void
    {
        $analyzer = $this->analyzer(budget: 5000, scanSeconds: 1.5);

        $measurement = $analyzer->analyze()->measurement;

        self::assertSame(1500, $measurement->getDurationMs(), 'the file scan took 1.5 s');
    }

    private function analyzer(
        int $budget,
        string $source = 'budget',
        bool $databaseFails = false,
        bool $complete = true,
        bool $filesystem = true,
        ?BufferingLogger $logger = null,
        float $scanSeconds = 0.0,
    ): StorageAnalyzer {
        $clock = new MockClock(new \DateTimeImmutable('2026-10-25 23:30:00', new \DateTimeZone('UTC')));
        $settings = new StorageSettings(80, 90, 99, $budget, $source, 36);
        $scan = new FileScan(
            [
                new StorageMeasurementItem(StorageLocation::Project, StorageCategory::Application, 'vendor', 2500),
                $complete
                    ? new StorageMeasurementItem(StorageLocation::Project, StorageCategory::Imports, 'var_imports', 500)
                    : new StorageMeasurementItem(StorageLocation::PreviousRelease, StorageCategory::Other, 'release', null, MeasurementItemStatus::Failed, '10'),
            ],
            12,
            $complete ? [] : ['/app/releases/10: not a readable directory'],
            $complete,
        );

        return new StorageAnalyzer(
            new class implements StorageLayoutDetectorInterface {
                #[\Override]
                public function detect(): StorageLayout
                {
                    return StorageLayout::standalone('/app');
                }
            },
            new readonly class($scan, $clock, $scanSeconds) implements FileStorageScannerInterface {
                public function __construct(private FileScan $scan, private MockClock $clock, private float $seconds)
                {
                }

                #[\Override]
                public function scan(StorageLayout $layout): FileScan
                {
                    $this->clock->sleep($this->seconds);

                    return $this->scan;
                }
            },
            new readonly class($databaseFails) implements DatabaseSizeReaderInterface {
                public function __construct(private bool $fails)
                {
                }

                #[\Override]
                public function bytes(): int
                {
                    if ($this->fails) {
                        throw new \RuntimeException('connection refused');
                    }

                    return 1000;
                }
            },
            new readonly class($filesystem) implements FilesystemSpaceReaderInterface {
                public function __construct(private bool $available)
                {
                }

                #[\Override]
                public function read(string $path): ?FilesystemSpace
                {
                    return $this->available ? new FilesystemSpace(100_000, 30_000) : null;
                }
            },
            new CapacityResolver($settings, [new BudgetCapacityProvider($settings), new FilesystemCapacityProvider()]),
            $settings,
            $clock,
            new ClockDurationClock($clock),
            $logger ?? new NullLogger(),
        );
    }
}
