<?php

declare(strict_types=1);

namespace App\Tests\Storage\Unit\Application\View;

use App\Storage\Application\Contract\DatabaseTableSizeReaderInterface;
use App\Storage\Application\Contract\StorageMeasurementRepositoryInterface;
use App\Storage\Application\DTO\DatabaseTableSize;
use App\Storage\Application\StorageSettings;
use App\Storage\Application\View\StorageDiskUsageBuilder;
use App\Storage\Application\View\StorageReportService;
use App\Storage\Application\View\StorageSummaryBuilder;
use App\Storage\Domain\Entity\StorageMeasurement;
use App\Tests\Support\Storage\StorageMeasurementBuilder;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\ErrorHandler\BufferingLogger;

final class StorageReportServiceTest extends TestCase
{
    public function testHasNoSummaryBeforeTheFirstMeasurement(): void
    {
        $service = $this->service($this->repository(null), self::createStub(DatabaseTableSizeReaderInterface::class));

        $summary = $service->summary();

        self::assertNull($summary);
    }

    public function testHasNoDiskUsageAndReadsNoTablesBeforeTheFirstMeasurement(): void
    {
        $tables = $this->createMock(DatabaseTableSizeReaderInterface::class);
        $tables->expects(self::never())->method('largestTables');
        $service = $this->service($this->repository(null), $tables);

        $usage = $service->diskUsage();

        self::assertNull($usage);
    }

    public function testTheSummaryShowsTheLatestMeasurement(): void
    {
        $service = $this->service($this->repository(StorageMeasurementBuilder::forView('2026-10-25')), $this->tables([]));

        $summary = $service->summary();

        self::assertSame(1000, $summary?->capacityBytes);
    }

    public function testTheDiskUsageReadsOneYearOfHistory(): void
    {
        $latest = StorageMeasurementBuilder::forView('2026-10-25');
        $older = StorageMeasurementBuilder::forView('2026-10-24');
        $since = [];
        $repository = self::createStub(StorageMeasurementRepositoryInterface::class);
        $repository->method('latest')->willReturn($latest);
        $repository->method('findSince')->willReturnCallback(static function (\DateTimeImmutable $day) use (&$since, $older, $latest): array {
            $since[] = $day->format('Y-m-d');

            return [$older, $latest];
        });
        $service = $this->service($repository, $this->tables([]));

        $usage = $service->diskUsage();

        self::assertSame(['2025-10-26'], $since, '365 days including the day of the latest measurement');
        self::assertSame(['2026-10-24', '2026-10-25'], $usage?->history->days);
    }

    public function testTheDiskUsageShowsTheLargestTables(): void
    {
        $limits = [];
        $table = new DatabaseTableSize('public', 'import', 10);
        $tables = self::createStub(DatabaseTableSizeReaderInterface::class);
        $tables->method('largestTables')->willReturnCallback(static function (int $limit) use (&$limits, $table): array {
            $limits[] = $limit;

            return [$table];
        });
        $service = $this->service($this->repository(StorageMeasurementBuilder::forView()), $tables);

        $usage = $service->diskUsage();

        self::assertSame([10], $limits);
        self::assertSame([$table], $usage?->largestTables);
    }

    public function testShowsThePageWithoutTablesWhenTheTableSizesCannotBeRead(): void
    {
        $service = $this->service($this->repository(StorageMeasurementBuilder::forView()), $this->failingTables());

        $usage = $service->diskUsage();

        self::assertNotNull($usage);
        self::assertNull($usage->largestTables);
    }

    public function testLogsAWarningWhenTheTableSizesCannotBeRead(): void
    {
        $logger = new BufferingLogger();
        $service = $this->service($this->repository(StorageMeasurementBuilder::forView()), $this->failingTables(), $logger);

        $service->diskUsage();

        $logs = $logger->cleanLogs();
        self::assertCount(1, $logs);
        self::assertSame('warning', $logs[0][0]);
    }

    private function repository(?StorageMeasurement $latest): StorageMeasurementRepositoryInterface
    {
        $repository = self::createStub(StorageMeasurementRepositoryInterface::class);
        $repository->method('latest')->willReturn($latest);
        $repository->method('findSince')->willReturn($latest instanceof StorageMeasurement ? [$latest] : []);

        return $repository;
    }

    /**
     * @param list<DatabaseTableSize> $largest
     */
    private function tables(array $largest): DatabaseTableSizeReaderInterface
    {
        $tables = self::createStub(DatabaseTableSizeReaderInterface::class);
        $tables->method('largestTables')->willReturn($largest);

        return $tables;
    }

    private function failingTables(): DatabaseTableSizeReaderInterface
    {
        $tables = self::createStub(DatabaseTableSizeReaderInterface::class);
        $tables->method('largestTables')->willThrowException(new \RuntimeException('Table sizes are only supported on PostgreSQL.'));

        return $tables;
    }

    private function service(
        StorageMeasurementRepositoryInterface $repository,
        DatabaseTableSizeReaderInterface $tables,
        ?LoggerInterface $logger = null,
    ): StorageReportService {
        $settings = new StorageSettings(80, 90, 99, 1000, 'budget', 36);
        $summaryBuilder = new StorageSummaryBuilder($settings, new MockClock(new \DateTimeImmutable('2026-10-25 12:00')));

        return new StorageReportService(
            $repository,
            $tables,
            $summaryBuilder,
            new StorageDiskUsageBuilder($summaryBuilder, $settings),
            $logger ?? new NullLogger(),
        );
    }
}
