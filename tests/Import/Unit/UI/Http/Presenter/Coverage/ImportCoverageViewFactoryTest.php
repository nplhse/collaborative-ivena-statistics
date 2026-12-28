<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\UI\Http\Presenter\Coverage;

use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use App\Import\Domain\ValueObject\ImportDataCoverage;
use App\Import\UI\Http\Presenter\Coverage\ImportCoverageState;
use App\Import\UI\Http\Presenter\Coverage\ImportCoverageView;
use App\Import\UI\Http\Presenter\Coverage\ImportCoverageViewFactory;
use App\Import\UI\Http\Presenter\Coverage\ImportCoverageWeek;
use App\Shared\Application\DataCoverage\CoverageState;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(ImportCoverageViewFactory::class)]
#[CoversClass(ImportCoverageView::class)]
final class ImportCoverageViewFactoryTest extends TestCase
{
    /**
     * @return iterable<string, array{ImportStatus, ?ImportDataCoverage, ImportCoverageState}>
     */
    public static function fallbacks(): iterable
    {
        $coverage = self::coverage(['2026-09-01' => 1]);

        yield 'pending' => [ImportStatus::PENDING, null, ImportCoverageState::Pending];
        yield 'running keeps an older summary hidden' => [ImportStatus::RUNNING, $coverage, ImportCoverageState::Pending];
        yield 'failed' => [ImportStatus::FAILED, $coverage, ImportCoverageState::Unavailable];
        yield 'cancelled' => [ImportStatus::CANCELLED, null, ImportCoverageState::Unavailable];
        yield 'not calculated' => [ImportStatus::COMPLETED, null, ImportCoverageState::NotCalculated];
        yield 'no records' => [ImportStatus::PARTIAL, ImportDataCoverage::empty(), ImportCoverageState::Empty];
    }

    #[Test]
    #[DataProvider('fallbacks')]
    public function showsAFallbackUnlessAFinishedImportHasRecords(ImportStatus $status, ?ImportDataCoverage $coverage, ImportCoverageState $expected): void
    {
        $view = new ImportCoverageViewFactory()->create($this->import(ImportType::ALLOCATION, $status, $coverage));

        self::assertSame($expected, $view->state);
        self::assertFalse($view->isAvailable());
        self::assertSame([], $view->weeks);
    }

    #[Test]
    public function allocationImportsListPotentialGaps(): void
    {
        $view = new ImportCoverageViewFactory()->create($this->import(ImportType::ALLOCATION, ImportStatus::COMPLETED, self::coverage([
            '2026-09-01' => 10,
            '2026-09-02' => 5,
            '2026-09-05' => 1,
            '2026-09-07' => 2,
        ])));

        self::assertTrue($view->isAvailable());
        self::assertTrue($view->detectsGaps);
        self::assertSame('01.09.2026', $view->firstDay);
        self::assertSame('07.09.2026', $view->lastDay);
        self::assertSame('01.09.2026 00:00', $view->firstAt);
        self::assertSame(7, $view->periodDays);
        self::assertSame(4, $view->daysWithData);
        self::assertSame(3, $view->daysWithoutData);
        self::assertCount(2, $view->gaps);
        self::assertSame(['03.09.2026', '04.09.2026', 2], [$view->gaps[0]->firstDay->format('d.m.Y'), $view->gaps[0]->lastDay->format('d.m.Y'), $view->gaps[0]->days]);
        self::assertSame(['06.09.2026', '06.09.2026', 1], [$view->gaps[1]->firstDay->format('d.m.Y'), $view->gaps[1]->lastDay->format('d.m.Y'), $view->gaps[1]->days]);
    }

    #[Test]
    public function calendarPadsWholeWeeksAndUsesFourLevels(): void
    {
        // 2026-09-01 is a Tuesday, 2026-09-07 a Monday.
        $view = new ImportCoverageViewFactory()->create($this->import(ImportType::ALLOCATION, ImportStatus::COMPLETED, self::coverage([
            '2026-09-01' => 10,
            '2026-09-02' => 5,
            '2026-09-07' => 2,
        ])));

        self::assertCount(2, $view->weeks);
        $first = $view->weeks[0]->days;
        self::assertCount(7, $first);
        self::assertSame(['31.08.2026', null], [$first[0]->day, $first[0]->state]);
        self::assertSame([CoverageState::Covered, 10, 4], [$first[1]->state, $first[1]->count, $first[1]->level]);
        self::assertSame(2, $first[2]->level);
        self::assertSame([CoverageState::Gap, 0], [$first[3]->state, $first[3]->level]);
        self::assertSame([CoverageState::Covered, 1], [$view->weeks[1]->days[0]->state, $view->weeks[1]->days[0]->level]);
        self::assertNull($view->weeks[1]->days[6]->state);
        self::assertSame('2026-09-01', $view->weeks[0]->month?->format('Y-m-d'));
        self::assertNull($view->weeks[1]->month);
    }

    #[Test]
    public function monthLabelsDoNotOverlap(): void
    {
        // Starts on Sunday 2026-08-30: August only has one week of room before September.
        $view = new ImportCoverageViewFactory()->create($this->import(ImportType::ALLOCATION, ImportStatus::COMPLETED, self::coverage([
            '2026-08-30' => 1,
            '2026-10-20' => 1,
        ])));

        $labels = array_values(array_filter(array_map(
            static fn (ImportCoverageWeek $week): ?string => $week->month?->format('Y-m'),
            $view->weeks,
        )));
        self::assertSame(['2026-09', '2026-10'], $labels);
    }

    #[Test]
    public function closureImportsDoNotFlagDaysWithoutClosures(): void
    {
        $view = new ImportCoverageViewFactory()->create($this->import(ImportType::CLOSURE, ImportStatus::COMPLETED, self::coverage([
            '2026-09-01' => 1,
            '2026-09-05' => 3,
        ])));

        self::assertTrue($view->isAvailable());
        self::assertFalse($view->detectsGaps);
        self::assertSame(CoverageState::NoRecords, $view->weeks[0]->days[2]->state);
    }

    #[Test]
    public function listsAllGapsAndOmitsTheCalendarForLongPeriods(): void
    {
        // 210 days with one record each, every other day from 2025-01-01: 209 one-day gaps.
        $import = $this->import(ImportType::ALLOCATION, ImportStatus::COMPLETED, self::coverage($this->everyOtherDay('2025-01-01', 210)));

        $view = new ImportCoverageViewFactory()->create($import);

        self::assertSame(419, $view->periodDays);
        self::assertCount(209, $view->gaps, 'All gaps are listed.');
        self::assertSame([], $view->weeks);
    }

    private function import(ImportType $type, ImportStatus $status, ?ImportDataCoverage $coverage): Import
    {
        $import = new Import()->setType($type)->setStatus($status);
        $import->applyDataCoverage($coverage);

        return $import;
    }

    /**
     * @return array<string, int>
     */
    private function everyOtherDay(string $firstDay, int $days): array
    {
        $dailyCounts = [];
        $day = new \DateTimeImmutable($firstDay);
        for ($i = 0; $i < $days; ++$i) {
            $dailyCounts[$day->format('Y-m-d')] = 1;
            $day = $day->modify('+2 days');
        }

        return $dailyCounts;
    }

    /**
     * @param array<string, int> $dailyCounts
     */
    private static function coverage(array $dailyCounts): ImportDataCoverage
    {
        $days = array_keys($dailyCounts);
        sort($days);

        return new ImportDataCoverage(
            array_sum($dailyCounts),
            new \DateTimeImmutable($days[0].' 00:00:00'),
            new \DateTimeImmutable($days[\count($days) - 1].' 23:00:00'),
            $dailyCounts,
        );
    }
}
