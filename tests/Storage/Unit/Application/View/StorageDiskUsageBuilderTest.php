<?php

declare(strict_types=1);

namespace App\Tests\Storage\Unit\Application\View;

use App\Storage\Application\DTO\DatabaseTableSize;
use App\Storage\Application\DTO\StorageCategoryRow;
use App\Storage\Application\DTO\StorageContributorRow;
use App\Storage\Application\DTO\StorageDiskUsage;
use App\Storage\Application\DTO\StorageLocationRow;
use App\Storage\Application\StorageSettings;
use App\Storage\Application\View\StorageDiskUsageBuilder;
use App\Storage\Application\View\StorageSummaryBuilder;
use App\Storage\Domain\Entity\StorageMeasurement;
use App\Storage\Domain\Enum\CapacityLevel;
use App\Storage\Domain\Enum\CapacitySource;
use App\Storage\Domain\Enum\MeasurementItemFlag;
use App\Storage\Domain\Enum\MeasurementItemStatus;
use App\Storage\Domain\Enum\MeasurementMode;
use App\Storage\Domain\Enum\StorageCategory;
use App\Storage\Domain\Enum\StorageLocation;
use App\Storage\Domain\ValueObject\StorageMeasurementItem;
use App\Tests\Support\Storage\StorageMeasurementBuilder;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class StorageDiskUsageBuilderTest extends TestCase
{
    public function testComparesWithTheMeasurementsAWeekAndAMonthAgo(): void
    {
        [$latest, $measurements] = $this->growingMeasurements();

        $usage = $this->builder()->build($latest, $measurements, null);

        self::assertSame('2026-10-18', $usage->compared7DaysOn?->format('Y-m-d'));
        self::assertSame('2026-09-23', $usage->compared30DaysOn?->format('Y-m-d'), 'two days before the comparison day is within the tolerance');
    }

    public function testListsEveryCategoryInDisplayOrder(): void
    {
        [$latest, $measurements] = $this->growingMeasurements();

        $usage = $this->builder()->build($latest, $measurements, null);

        self::assertSame(
            ['database', 'imports', 'media', 'application', 'temporary', 'other'],
            array_map(static fn (StorageCategoryRow $row): string => $row->category->value, $usage->categories),
        );
    }

    public function testACategoryHasItsBytesShareAndChanges(): void
    {
        [$latest, $measurements] = $this->growingMeasurements();

        $database = $this->category($this->builder()->build($latest, $measurements, null), 'database');

        self::assertSame(400, $database->bytes);
        self::assertSame(40.0, $database->sharePercent, '400 of 1000 bytes');
        self::assertSame(50, $database->delta7Days, '400 - 350');
        self::assertSame(300, $database->delta30Days, '400 - 100');
        self::assertTrue($database->complete);
        self::assertFalse($database->failed);
    }

    public function testACategorySumsItsContributorsOverAllLocations(): void
    {
        [$latest, $measurements] = $this->growingMeasurements();

        $application = $this->category($this->builder()->build($latest, $measurements, null), 'application');

        self::assertSame(300, $application->bytes, '150 + 100 vendor + 50 source');
        self::assertSame(150, $application->delta7Days, '300 - 150');
        self::assertSame(300, $application->delta30Days, 'nothing a month ago');
        self::assertSame(['vendor', 'source'], array_map(static fn (StorageContributorRow $row): string => $row->contributor, $application->contributors));
    }

    public function testAContributorHasItsBytesShareAndChange(): void
    {
        [$latest, $measurements] = $this->growingMeasurements();

        $vendor = $this->category($this->builder()->build($latest, $measurements, null), 'application')->contributors[0];

        self::assertSame(250, $vendor->bytes, '150 in the current and 100 in the previous release');
        self::assertSame(25.0, $vendor->sharePercent);
        self::assertSame(100, $vendor->delta7Days, '250 - 150');
        self::assertSame(MeasurementItemStatus::Measured, $vendor->status);
        self::assertSame('storage.contributor.vendor', $vendor->labelKey());
    }

    public function testANewContributorGrowsFromNothing(): void
    {
        [$latest, $measurements] = $this->growingMeasurements();

        $source = $this->category($this->builder()->build($latest, $measurements, null), 'application')->contributors[1];

        self::assertSame(50, $source->delta7Days);
    }

    public function testAnEmptyCategoryHasNoBytesAndNoChange(): void
    {
        [$latest, $measurements] = $this->growingMeasurements();

        $media = $this->category($this->builder()->build($latest, $measurements, null), 'media');

        self::assertSame(0, $media->bytes);
        self::assertSame([], $media->contributors);
        self::assertSame(0, $media->delta7Days);
    }

    public function testAComparisonOutsideTheToleranceIsSkipped(): void
    {
        [$latest, $measurements] = $this->partlyFailedMeasurements();

        $usage = $this->builder()->build($latest, $measurements, []);

        self::assertSame('2026-10-17', $usage->compared7DaysOn?->format('Y-m-d'));
        self::assertNull($usage->compared30DaysOn, 'no measurement within two days of 2026-09-25');
    }

    public function testAFailedCategoryHasNoBytesAndNoChange(): void
    {
        [$latest, $measurements] = $this->partlyFailedMeasurements();

        $database = $this->category($this->builder()->build($latest, $measurements, []), 'database');

        self::assertTrue($database->failed);
        self::assertFalse($database->complete);
        self::assertNull($database->delta7Days);
        self::assertNull($database->contributors[0]->bytes);
        self::assertNull($database->contributors[0]->sharePercent);
        self::assertSame(MeasurementItemStatus::Failed, $database->contributors[0]->status);
    }

    public function testAnIncompleteCategoryKeepsItsBytesAndChange(): void
    {
        [$latest, $measurements] = $this->partlyFailedMeasurements();

        $imports = $this->category($this->builder()->build($latest, $measurements, []), 'imports');

        self::assertFalse($imports->failed);
        self::assertFalse($imports->complete);
        self::assertSame([MeasurementItemFlag::Incomplete], $imports->flags);
        self::assertSame(100, $imports->delta7Days, '300 - 200');
        self::assertNull($imports->delta30Days);
        self::assertSame(100.0, $imports->sharePercent, 'the only measured bytes');
    }

    public function testAnUnavailableContributorKeepsItsStatus(): void
    {
        [$latest, $measurements] = $this->partlyFailedMeasurements();

        $other = $this->category($this->builder()->build($latest, $measurements, []), 'other');

        self::assertSame(MeasurementItemStatus::Unavailable, $other->contributors[0]->status);
    }

    public function testKeepsAnEmptyListOfTables(): void
    {
        [$latest, $measurements] = $this->partlyFailedMeasurements();

        $usage = $this->builder()->build($latest, $measurements, []);

        self::assertSame([], $usage->largestTables);
    }

    public function testOrdersLocationsFromCurrentReleaseToDatabase(): void
    {
        $latest = $this->deployerMeasurement();

        $usage = $this->builder()->build($latest, [$latest], null);

        self::assertTrue($usage->isDeployer());
        self::assertSame(
            ['current_release:12', 'previous_release:11', 'previous_release:10', 'shared:', 'deploy_root:', 'database:'],
            array_map(static fn (StorageLocationRow $row): string => $row->location->value.':'.$row->detail, $usage->locations),
        );
    }

    public function testAPreviousReleaseSumsItsItemsWithTheirFlags(): void
    {
        $latest = $this->deployerMeasurement();

        $previous = $this->builder()->build($latest, [$latest], null)->locations[1];

        self::assertSame(300, $previous->bytes, '250 vendor + 50 media');
        self::assertSame(30.0, $previous->sharePercent, '300 of 1000 bytes');
        self::assertSame([MeasurementItemFlag::LeftoverInRelease], $previous->flags);
        self::assertSame(['vendor', 'media_uploads'], array_map(static fn (StorageContributorRow $row): string => $row->contributor, $previous->contributors));
        self::assertSame(StorageCategory::Media, $previous->contributors[1]->category);
    }

    public function testLocationContributorsHaveNoChange(): void
    {
        $latest = $this->deployerMeasurement();

        $previous = $this->builder()->build($latest, [$latest], null)->locations[1];

        self::assertNull($previous->contributors[0]->delta7Days, 'release names differ from day to day');
    }

    public function testTheSharedLocationSumsItsItems(): void
    {
        $latest = $this->deployerMeasurement();

        $shared = $this->builder()->build($latest, [$latest], null)->locations[3];

        self::assertSame(300, $shared->bytes, '200 media + 100 geodata');
        self::assertTrue($shared->complete);
        self::assertFalse($shared->failed);
    }

    public function testAStandaloneMeasurementIsNoDeployer(): void
    {
        $latest = $this->standaloneMeasurement();

        $usage = $this->builder()->build($latest, [$latest], null);

        self::assertFalse($usage->isDeployer());
    }

    public function testComparesTheBudgetWithTheApplicationUsage(): void
    {
        $latest = $this->standaloneMeasurement();

        $capacity = $this->builder()->build($latest, [$latest], null)->capacity;

        self::assertSame(CapacitySource::Budget, $capacity->activeSource);
        self::assertSame(1000, $capacity->budgetBytes);
        self::assertSame(850, $capacity->budgetUsedBytes);
        self::assertSame(85.0, $capacity->budgetUsedPercent);
        self::assertSame(CapacityLevel::Notice, $capacity->budgetLevel);
        self::assertSame(80, $capacity->thresholds->noticePercent);
    }

    public function testComparesTheFilesystemWithEverythingOnTheDisk(): void
    {
        $latest = $this->standaloneMeasurement();

        $capacity = $this->builder()->build($latest, [$latest], null)->capacity;

        self::assertSame(9500, $capacity->filesystemUsedBytes, '10000 total - 500 free');
        self::assertSame(95.0, $capacity->filesystemUsedPercent);
        self::assertSame(CapacityLevel::Warning, $capacity->filesystemLevel);
    }

    public function testWithoutBudgetOrFilesystemTheCapacityIsEmpty(): void
    {
        $latest = StorageMeasurementBuilder::forView(source: CapacitySource::None, budgetBytes: null, filesystemTotalBytes: null, filesystemFreeBytes: null, level: CapacityLevel::Unknown);

        $capacity = $this->builder()->build($latest, [$latest], null)->capacity;

        self::assertFalse($capacity->hasBudget());
        self::assertNull($capacity->budgetUsedPercent);
        self::assertSame(CapacityLevel::Unknown, $capacity->budgetLevel);
        self::assertFalse($capacity->hasFilesystem());
        self::assertNull($capacity->filesystemUsedBytes);
        self::assertNull($capacity->filesystemUsedPercent);
        self::assertSame(CapacityLevel::Unknown, $capacity->filesystemLevel);
    }

    public function testBuildsTheHistoryPerDay(): void
    {
        [$latest, $measurements] = $this->twoDays();

        $history = $this->builder()->build($latest, $measurements, null)->history;

        self::assertFalse($history->isEmpty());
        self::assertSame(['2026-10-24', '2026-10-25'], $history->days);
        self::assertSame([800, 1000], $history->capacity);
    }

    public function testTheHistoryChartHasOneSeriesPerCategory(): void
    {
        [$latest, $measurements] = $this->twoDays();

        $chart = $this->builder()->build($latest, $measurements, null)->history->toChartValue();

        self::assertSame(['2026-10-24', '2026-10-25'], $chart['days']);
        self::assertCount(6, $chart['series']);
        self::assertSame(['key' => 'database', 'color' => '#206bc4', 'data' => [100, 120]], $chart['series'][0]);
        self::assertSame([0, 30], $chart['series'][2]['data'], 'media did not exist the day before');
        self::assertSame([800, 1000], $chart['capacity']);
    }

    public function testWithoutMeasurementsTheHistoryIsEmpty(): void
    {
        $latest = StorageMeasurementBuilder::forView();

        $history = $this->builder()->build($latest, [], [])->history;

        self::assertTrue($history->isEmpty());
    }

    public function testComputesTheShareOfATableInTheDatabase(): void
    {
        $latest = StorageMeasurementBuilder::forView(databaseBytes: 2000);
        $table = new DatabaseTableSize('public', 'import', 500);

        $usage = $this->builder()->build($latest, [$latest], [$table]);

        self::assertSame(25.0, $usage->tableSharePercent($table), '500 of 2000 bytes');
    }

    public function testKeepsTheDatabaseSizeAndTheLargestTables(): void
    {
        $latest = StorageMeasurementBuilder::forView(databaseBytes: 2000);
        $tables = [new DatabaseTableSize('public', 'import', 500), new DatabaseTableSize('audit', 'entry', 100)];

        $usage = $this->builder()->build($latest, [$latest], $tables);

        self::assertSame(2000, $usage->databaseBytes);
        self::assertSame($tables, $usage->largestTables);
    }

    public function testWithoutDatabaseSizeATableHasNoShare(): void
    {
        $latest = StorageMeasurementBuilder::forView();
        $table = new DatabaseTableSize('public', 'import', 500);

        $usage = $this->builder()->build($latest, [], [$table]);

        self::assertNull($usage->tableSharePercent($table));
    }

    /**
     * The database grows, a release moves on and a contributor is new; the measurement a month ago lies two days
     * before the comparison day.
     *
     * @return array{StorageMeasurement, list<StorageMeasurement>}
     */
    private function growingMeasurements(): array
    {
        $latest = StorageMeasurementBuilder::forView('2026-10-25', [
            new StorageMeasurementItem(StorageLocation::Database, StorageCategory::Database, 'database', 400),
            new StorageMeasurementItem(StorageLocation::Shared, StorageCategory::Imports, 'var_imports', 300),
            new StorageMeasurementItem(StorageLocation::CurrentRelease, StorageCategory::Application, 'vendor', 150, locationDetail: '12'),
            new StorageMeasurementItem(StorageLocation::PreviousRelease, StorageCategory::Application, 'vendor', 100, locationDetail: '11'),
            new StorageMeasurementItem(StorageLocation::CurrentRelease, StorageCategory::Application, 'source', 50, locationDetail: '12'),
        ], usedBytes: 1000);
        $weekAgo = StorageMeasurementBuilder::forView('2026-10-18', [
            new StorageMeasurementItem(StorageLocation::Database, StorageCategory::Database, 'database', 350),
            new StorageMeasurementItem(StorageLocation::Shared, StorageCategory::Imports, 'var_imports', 300),
            new StorageMeasurementItem(StorageLocation::CurrentRelease, StorageCategory::Application, 'vendor', 150, locationDetail: '11'),
        ], usedBytes: 800);
        $monthAgo = StorageMeasurementBuilder::forView('2026-09-23', [
            new StorageMeasurementItem(StorageLocation::Database, StorageCategory::Database, 'database', 100),
        ], usedBytes: 100);

        return [$latest, [$monthAgo, $weekAgo, $latest]];
    }

    /**
     * The database failed, the imports are incomplete and one item is unavailable; the oldest measurement is too
     * old for the month comparison.
     *
     * @return array{StorageMeasurement, list<StorageMeasurement>}
     */
    private function partlyFailedMeasurements(): array
    {
        $latest = StorageMeasurementBuilder::forView('2026-10-25', [
            new StorageMeasurementItem(StorageLocation::Database, StorageCategory::Database, 'database', null, MeasurementItemStatus::Failed),
            new StorageMeasurementItem(StorageLocation::Shared, StorageCategory::Imports, 'var_imports', 300, flags: [MeasurementItemFlag::Incomplete]),
            new StorageMeasurementItem(StorageLocation::Shared, StorageCategory::Other, 'shared_other', null, MeasurementItemStatus::Unavailable),
        ], usedBytes: null, level: CapacityLevel::Unknown);
        $tooOld = StorageMeasurementBuilder::forView('2026-10-14', [
            new StorageMeasurementItem(StorageLocation::Shared, StorageCategory::Imports, 'var_imports', 100),
        ], usedBytes: 100);
        $weekAgo = StorageMeasurementBuilder::forView('2026-10-17', [
            new StorageMeasurementItem(StorageLocation::Database, StorageCategory::Database, 'database', 100),
            new StorageMeasurementItem(StorageLocation::Shared, StorageCategory::Imports, 'var_imports', 200),
        ], usedBytes: 300);

        return [$latest, [$tooOld, $weekAgo, $latest]];
    }

    private function deployerMeasurement(): StorageMeasurement
    {
        return StorageMeasurementBuilder::forView('2026-10-25', [
            new StorageMeasurementItem(StorageLocation::Shared, StorageCategory::Media, 'media_uploads', 200),
            new StorageMeasurementItem(StorageLocation::Shared, StorageCategory::Other, 'geodata', 100),
            new StorageMeasurementItem(StorageLocation::CurrentRelease, StorageCategory::Application, 'vendor', 300, locationDetail: '12'),
            new StorageMeasurementItem(StorageLocation::PreviousRelease, StorageCategory::Application, 'vendor', 250, locationDetail: '11'),
            new StorageMeasurementItem(StorageLocation::PreviousRelease, StorageCategory::Media, 'media_uploads', 50, locationDetail: '11', flags: [MeasurementItemFlag::LeftoverInRelease]),
            new StorageMeasurementItem(StorageLocation::PreviousRelease, StorageCategory::Application, 'vendor', 0, locationDetail: '10'),
            new StorageMeasurementItem(StorageLocation::DeployRoot, StorageCategory::Other, 'deploy_metadata', 10),
            new StorageMeasurementItem(StorageLocation::Database, StorageCategory::Database, 'database', 90),
        ], usedBytes: 1000);
    }

    private function standaloneMeasurement(): StorageMeasurement
    {
        return StorageMeasurementBuilder::forView(
            '2026-10-25',
            [new StorageMeasurementItem(StorageLocation::Project, StorageCategory::Application, 'source', 850)],
            usedBytes: 850,
            budgetBytes: 1000,
            filesystemTotalBytes: 10_000,
            filesystemFreeBytes: 500,
            level: CapacityLevel::Notice,
            mode: MeasurementMode::Standalone,
        );
    }

    /**
     * @return array{StorageMeasurement, list<StorageMeasurement>}
     */
    private function twoDays(): array
    {
        $older = StorageMeasurementBuilder::forView('2026-10-24', [
            new StorageMeasurementItem(StorageLocation::Database, StorageCategory::Database, 'database', 100),
        ], usedBytes: 100, capacityBytes: 800, budgetBytes: 800);
        $latest = StorageMeasurementBuilder::forView('2026-10-25', [
            new StorageMeasurementItem(StorageLocation::Database, StorageCategory::Database, 'database', 120),
            new StorageMeasurementItem(StorageLocation::Shared, StorageCategory::Media, 'media_uploads', 30),
        ], usedBytes: 150);

        return [$latest, [$older, $latest]];
    }

    private function category(StorageDiskUsage $usage, string $key): StorageCategoryRow
    {
        $rows = array_values(array_filter($usage->categories, static fn (StorageCategoryRow $row): bool => $row->category->value === $key));

        return $rows[0] ?? throw new \LogicException(sprintf('No category "%s".', $key));
    }

    private function builder(): StorageDiskUsageBuilder
    {
        $settings = new StorageSettings(80, 90, 99, 1000, 'budget', 36);

        return new StorageDiskUsageBuilder(
            new StorageSummaryBuilder($settings, new MockClock(new \DateTimeImmutable('2026-10-25 12:00'))),
            $settings,
        );
    }
}
