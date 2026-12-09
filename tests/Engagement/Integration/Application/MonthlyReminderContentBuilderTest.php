<?php

declare(strict_types=1);

namespace App\Tests\Engagement\Integration\Application;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Enum\AllocationUrgency;
use App\Allocation\Domain\Enum\SubmissionRhythm;
use App\Allocation\Infrastructure\Factory\AllocationFactory;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Engagement\Application\Dto\MonthlyReminderContent;
use App\Engagement\Application\MonthlyReminderContentBuilder;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Statistics\Application\Contract\AllocationStatsProjectionRebuildInterface;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

use function Zenstruck\Foundry\Persistence\flush_after;

/**
 * The reminder of 01.07.2026 reports May 2026 (upload month June). The hospital's only import was created on
 * 10.05.2026, 52 days before the reference date, so a hospital with allocations gets personalized content. The chart
 * and the submission months cover July 2025 to June 2026, the twelve months ending with the upload month (#1936).
 */
final class MonthlyReminderContentBuilderTest extends DatabaseKernelTestCase
{
    use ClockSensitiveTrait;

    private MonthlyReminderContentBuilder $builder;

    private \DateTimeImmutable $referenceDate;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        self::mockTime('2026-07-01 08:00:00');
        $this->builder = self::getContainer()->get(MonthlyReminderContentBuilder::class);
        $this->referenceDate = new \DateTimeImmutable('2026-07-01', new \DateTimeZone('Europe/Berlin'));
    }

    public function testHospitalWithoutDataGetsTheFallbackWithPlatformNumbers(): void
    {
        $hospital = $this->createHospital();

        $content = $this->builder->build($hospital, $this->referenceDate, 'en');

        self::assertFalse($content->isPersonalized);
        self::assertSame(0, $content->allocationCount);
        self::assertSame(['Keep your data current', 'Platform activity'], $this->insightTitles($content));
        self::assertSame([0, null, 0, 0], [$content->platformAllocationCount, $content->platformAllocationMomPercent, $content->platformActiveHospitals, $content->platformImports]);
        self::assertSame('No import yet', $content->lastImportLabel);
        self::assertTrue($content->lastImportStale);
        self::assertSame('Longest gap: 12 months (July 2025 – June 2026)', $content->longestSubmissionGapLabel);
    }

    /**
     * #2111 K3: the platform figure "active hospitals" uses the definition of the admin dashboard. Without a cycle
     * assessment, a participating hospital counts with a successful import in the last 30 days (02.06.–01.07.2026); a
     * hospital that does not participate never counts.
     */
    public function testThePlatformCountsActiveParticipatingHospitalsOnly(): void
    {
        $hospital = $this->createHospital();
        $active = HospitalFactory::createOne(['name' => 'Active Hospital']);
        $this->insertHospitalKpi($active, '2026-06-02', 10, 0);
        $tooLongAgo = HospitalFactory::createOne(['name' => 'Quiet Hospital']);
        $this->insertHospitalKpi($tooLongAgo, '2026-06-01', 10, 0);
        $notParticipating = HospitalFactory::createOne(['name' => 'Former Hospital', 'isParticipating' => false]);
        $this->insertHospitalKpi($notParticipating, '2026-06-20', 10, 0);

        $content = $this->builder->build($hospital, $this->referenceDate, 'en');

        self::assertFalse($content->isPersonalized);
        self::assertSame(1, $content->platformActiveHospitals);
    }

    /**
     * A hospital that uploaded every month up to the upload month June has all twelve months and no gap; July, the
     * month of the reminder, is not part of the window (#1936).
     */
    public function testAHospitalThatUploadedEveryMonthHasTwelveOfTwelveMonths(): void
    {
        $hospital = $this->createHospital();
        $this->createSuccessfulImports($hospital, ['2025-07', '2025-08', '2025-09', '2025-10', '2025-11', '2025-12', '2026-01', '2026-02', '2026-03', '2026-04', '2026-05', '2026-06']);

        $content = $this->builder->build($hospital, $this->referenceDate, 'en');

        self::assertSame([12, 12, 100], [$content->submissionPeriodsCompleted, $content->submissionPeriodsTotal, $content->submissionProgressPercent]);
        self::assertNull($content->longestSubmissionGapLabel);
    }

    /**
     * Successful imports in the given months, none in the others. The gap ends with its last missing month, not
     * with the success that closes it (#2138).
     *
     * @param list<string> $successMonths
     */
    #[DataProvider('submissionGapProvider')]
    public function testLongestGapEndsWithItsLastMissingMonth(array $successMonths, string $expected): void
    {
        $hospital = $this->createHospital();
        $this->createSuccessfulImports($hospital, $successMonths);

        $content = $this->builder->build($hospital, $this->referenceDate, 'en');

        self::assertSame($expected, $content->longestSubmissionGapLabel);
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     */
    public static function submissionGapProvider(): iterable
    {
        yield 'gap in the middle: January to March missing' => [
            ['2025-08', '2025-09', '2025-10', '2025-11', '2025-12', '2026-04', '2026-05', '2026-06'],
            'Longest gap: 3 months (January 2026 – March 2026)',
        ];
        yield 'gap at the start: July to October missing' => [
            ['2025-11', '2025-12', '2026-01', '2026-02', '2026-03', '2026-04', '2026-05', '2026-06'],
            'Longest gap: 4 months (July 2025 – October 2025)',
        ];
    }

    /**
     * 20 emergency allocations in May, 20 inpatient allocations in April: 20 in the reporting month, unchanged
     * against April. May is 100 % emergency, the hospital's last 12 months 50 %: +50.0 pp.
     */
    public function testHospitalWithAllocationsGetsPersonalizedNumbers(): void
    {
        $hospital = $this->createHospital();
        $import = $this->createImport($hospital);
        flush_after(function () use ($hospital, $import): void {
            $this->createAllocations($hospital, $import, 20, '2026-05-15', ['urgency' => AllocationUrgency::EMERGENCY]);
            $this->createAllocations($hospital, $import, 20, '2026-04-15', ['urgency' => AllocationUrgency::INPATIENT]);
        });
        $this->rebuildProjection($import);

        $content = $this->builder->build($hospital, $this->referenceDate, 'en');

        self::assertTrue($content->isPersonalized);
        self::assertSame([20, 0.0], [$content->allocationCount, $content->allocationMomPercent]);
        self::assertSame('Emergency Care share: 100.0% (+50.0 pp vs. your last 12 months)', $content->urgencyBenchmarkNote);
        self::assertSame([1, 12, 8], [$content->submissionPeriodsCompleted, $content->submissionPeriodsTotal, $content->submissionProgressPercent]);
        self::assertCount(12, $content->chartBars);
        self::assertNull($content->platformAllocationCount);
        self::assertSame([0, 0.0], [$content->closedDepartmentCount, $content->closedDepartmentSharePercent]);
    }

    /**
     * Without emergency cases there is no emergency share to compare: the urgency buckets (inpatient, outpatient) are
     * passed over and the note is left out (#2230: covered with fixed cases instead of random fixture data).
     */
    public function testNoEmergencyCasesGiveNoUrgencyNote(): void
    {
        $hospital = $this->createHospital();
        $import = $this->createImport($hospital);
        flush_after(function () use ($hospital, $import): void {
            $this->createAllocations($hospital, $import, 20, '2026-05-15', ['urgency' => AllocationUrgency::INPATIENT]);
            $this->createAllocations($hospital, $import, 10, '2026-04-15', ['urgency' => AllocationUrgency::OUTPATIENT]);
        });
        $this->rebuildProjection($import);

        $content = $this->builder->build($hospital, $this->referenceDate, 'en');

        self::assertTrue($content->isPersonalized);
        self::assertSame(20, $content->allocationCount);
        self::assertNull($content->urgencyBenchmarkNote);
    }

    /**
     * #2275: the year-over-year change of a monthly reminder compares the reporting month May 2026 (15 allocations) with
     * May 2025 (10), which lies before the chart (July 2025 – June 2026): +50.0 %.
     */
    public function testAMonthlyReminderComparesWithTheSameMonthAYearEarlier(): void
    {
        $hospital = $this->createHospital();
        $import = $this->createImport($hospital);
        flush_after(function () use ($hospital, $import): void {
            $this->createAllocations($hospital, $import, 15, '2026-05-15', []);
            $this->createAllocations($hospital, $import, 15, '2026-04-15', []);
            $this->createAllocations($hospital, $import, 10, '2025-05-15', []);
        });
        $this->rebuildProjection($import);

        $content = $this->builder->build($hospital, $this->referenceDate, 'en');

        self::assertSame([15, 0.0], [$content->allocationCount, $content->allocationMomPercent]);
        self::assertContains('Year-over-year volume', $this->insightTitles($content));
        self::assertContains('+50.0% allocations compared with the same month last year.', array_map(static fn (object $insight): string => $insight->body, $content->insights));
    }

    public function testMonthlyReportLinkOpensTheReportingMonthOfTheHospital(): void
    {
        $hospital = $this->createHospital();

        $content = $this->builder->build($hospital, $this->referenceDate, 'en');

        self::assertSame(
            sprintf('http://localhost/statistics/reports/monthly?scope=hospital&hospital=%d&period=month&year=2026&month=5', (int) $hospital->getId()),
            $content->reportUrl,
        );
    }

    /**
     * May: 4 of 20 allocations with a closed department (20.0 %); April: 2. +100.0 % against April.
     */
    public function testClosedDepartmentNumbersOfTheReportingMonth(): void
    {
        $hospital = $this->createHospital();
        $import = $this->createImport($hospital);
        flush_after(function () use ($hospital, $import): void {
            $this->createAllocations($hospital, $import, 4, '2026-05-15', ['departmentWasClosed' => true]);
            $this->createAllocations($hospital, $import, 16, '2026-05-16', ['departmentWasClosed' => false]);
            $this->createAllocations($hospital, $import, 2, '2026-04-15', ['departmentWasClosed' => true]);
        });
        $this->rebuildProjection($import);

        $content = $this->builder->build($hospital, $this->referenceDate, 'en');

        self::assertSame([4, 20.0, 100.0], [$content->closedDepartmentCount, $content->closedDepartmentSharePercent, $content->closedDepartmentMomPercent]);
    }

    /**
     * April: 15 of 100 records rejected, May: 5 of 100. Only May has allocations, so the last 12 months equal May
     * and no baseline insight competes.
     */
    public function testARejectionRateDownFrom15To5PercentGivesAnImportQualityInsight(): void
    {
        $hospital = $this->createHospital();
        $import = $this->createImport($hospital);
        flush_after(function () use ($hospital, $import): void {
            $this->createAllocations($hospital, $import, 20, '2026-05-15', ['urgency' => AllocationUrgency::EMERGENCY]);
        });
        $this->rebuildProjection($import);
        $this->insertHospitalKpi($hospital, '2026-04-01', 100, 15);
        $this->insertHospitalKpi($hospital, '2026-05-01', 100, 5);

        $content = $this->builder->build($hospital, $this->referenceDate, 'en');

        self::assertSame(['Import quality'], $this->insightTitles($content));
        self::assertSame('Rejection rate improved by 10.0 percentage points.', $content->insights[0]->body);
    }

    public function testGermanRecipientGetsGermanMonthNames(): void
    {
        $hospital = $this->createHospital();

        $content = $this->builder->build($hospital, $this->referenceDate, 'de');

        self::assertSame(['Mai 2026', 'Juni 2026'], [$content->reportingPeriodLabel, $content->uploadPeriodLabel]);
    }

    /**
     * Quarterly rhythm, reminder of 01.07.2026 (#2101): it asks for Q2 2026 and reports Q1 2026 against Q4 2025.
     * Q1: 10 allocations on 15.01. + 15 on 15.03. = 25; Q4 2025: 20 on 15.11.2025 → +25.0 %. The 12 allocations of
     * April belong to the upload quarter and are not counted. No allocations in Q1 2025: no year-over-year change.
     * Imports on 15.08.2025 (Q3) and 10.05.2026 (Q2): 2 of 4 quarters, longest gap Q4 2025 – Q1 2026.
     */
    public function testAQuarterlyHospitalGetsTheFiguresOfTheQuarter(): void
    {
        $hospital = $this->createHospital(SubmissionRhythm::Quarterly);
        $import = $this->createImport($hospital);
        $this->createSuccessfulImports($hospital, ['2025-08']);
        flush_after(function () use ($hospital, $import): void {
            $this->createAllocations($hospital, $import, 10, '2026-01-15', []);
            $this->createAllocations($hospital, $import, 15, '2026-03-15', []);
            $this->createAllocations($hospital, $import, 20, '2025-11-15', []);
            $this->createAllocations($hospital, $import, 12, '2026-04-15', []);
        });
        $this->rebuildProjection($import);

        $content = $this->builder->build($hospital, $this->referenceDate, 'en');

        self::assertSame(['quarter', '1st quarter 2026', '2nd quarter 2026'], [$content->periodUnit, $content->reportingPeriodLabel, $content->uploadPeriodLabel]);
        self::assertSame([25, 25.0], [$content->allocationCount, $content->allocationMomPercent]);
        self::assertSame(
            [['Q3 24', 0, false], ['Q4 24', 0, false], ['Q1 25', 0, false], ['Q2 25', 0, false], ['Q3 25', 0, false], ['Q4 25', 20, false], ['Q1 26', 25, true], ['Q2 26', 12, false]],
            array_map(static fn (object $bar): array => [$bar->label, $bar->allocationCount, $bar->isReportingMonth], $content->chartBars),
        );
        self::assertSame(['2025-Q3' => 'success', '2025-Q4' => 'missing', '2026-Q1' => 'missing', '2026-Q2' => 'success'], $content->submissionPeriods);
        self::assertSame(['2025-Q3' => 'Q3', '2025-Q4' => 'Q4', '2026-Q1' => 'Q1', '2026-Q2' => 'Q2'], $content->submissionLabels);
        self::assertSame([2, 4, 50], [$content->submissionPeriodsCompleted, $content->submissionPeriodsTotal, $content->submissionProgressPercent]);
        self::assertSame('Longest gap: 2 quarters (4th quarter 2025 – 1st quarter 2026)', $content->longestSubmissionGapLabel);
        self::assertSame(
            sprintf('http://localhost/statistics/?scope=hospital&hospital=%d&period=quarter&year=2026&quarter=1', (int) $hospital->getId()),
            $content->reportUrl,
        );
    }

    /**
     * Yearly rhythm, reminder of 04.01.2027 (#2101): it asks for 2026 and reports 2025 against 2024. 2025: 10
     * allocations in March + 20 in September = 30; 2024: 15 → +100.0 %. The chart shows the twelve months of 2025
     * and marks none. Imports on 20.03.2025 and 10.05.2026: 2 of 3 years. The last import is 239 days old: stale
     * for a monthly rhythm (90 days), not for a yearly one (545 days).
     */
    public function testAYearlyHospitalGetsTheFiguresOfTheYear(): void
    {
        self::mockTime('2027-01-04 08:00:00');
        $hospital = $this->createHospital(SubmissionRhythm::Yearly);
        $import = $this->createImport($hospital);
        ImportFactory::createOne(['hospital' => $hospital, 'createdBy' => $hospital->getOwner(), 'createdAt' => new \DateTimeImmutable('2025-03-20'), 'status' => ImportStatus::COMPLETED]);
        flush_after(function () use ($hospital, $import): void {
            $this->createAllocations($hospital, $import, 10, '2025-03-15', []);
            $this->createAllocations($hospital, $import, 20, '2025-09-15', []);
            $this->createAllocations($hospital, $import, 15, '2024-06-15', []);
        });
        $this->rebuildProjection($import);

        $content = $this->builder->build($hospital, new \DateTimeImmutable('2027-01-04', new \DateTimeZone('Europe/Berlin')), 'de');

        self::assertSame(['year', '2025', '2026', 2025], [$content->periodUnit, $content->reportingPeriodLabel, $content->uploadPeriodLabel, $content->reportingYear]);
        self::assertSame([30, 100.0], [$content->allocationCount, $content->allocationMomPercent]);
        self::assertSame(
            [0, 0, 10, 0, 0, 0, 0, 0, 20, 0, 0, 0],
            array_map(static fn (object $bar): int => $bar->allocationCount, $content->chartBars),
        );
        self::assertSame([], array_filter(array_map(static fn (object $bar): bool => $bar->isReportingMonth, $content->chartBars)));
        self::assertSame(['2024' => 'missing', '2025' => 'success', '2026' => 'success'], $content->submissionPeriods);
        self::assertSame([2, 3, 67], [$content->submissionPeriodsCompleted, $content->submissionPeriodsTotal, $content->submissionProgressPercent]);
        self::assertFalse($content->lastImportStale);
        self::assertSame(
            sprintf('http://localhost/statistics/?scope=hospital&hospital=%d&period=year&year=2025', (int) $hospital->getId()),
            $content->reportUrl,
        );
    }

    private function createHospital(?SubmissionRhythm $rhythm = null): Hospital
    {
        $owner = UserFactory::createOne(['email' => 'content-builder@example.test', 'isVerified' => true]);

        return HospitalFactory::createOne(['owner' => $owner, 'name' => 'Reminder Content Hospital', 'submissionRhythm' => $rhythm]);
    }

    private function createImport(Hospital $hospital): Import
    {
        // The allocations' defaults pick a random speciality, department, assignment and raw indication.
        SpecialityFactory::createOne();
        DepartmentFactory::createOne();
        AssignmentFactory::createOne();
        IndicationRawFactory::createOne();

        return ImportFactory::createOne([
            'hospital' => $hospital,
            'createdBy' => $hospital->getOwner(),
            'createdAt' => new \DateTimeImmutable('2026-05-10'),
            'status' => ImportStatus::COMPLETED,
        ]);
    }

    /**
     * @param list<string> $months `Y-m`
     */
    private function createSuccessfulImports(Hospital $hospital, array $months): void
    {
        foreach ($months as $month) {
            ImportFactory::createOne([
                'hospital' => $hospital,
                'createdBy' => $hospital->getOwner(),
                'createdAt' => new \DateTimeImmutable($month.'-15'),
                'status' => ImportStatus::COMPLETED,
            ]);
        }
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function createAllocations(Hospital $hospital, Import $import, int $count, string $createdAt, array $attributes): void
    {
        AllocationFactory::createMany($count, $attributes + [
            'import' => $import,
            'hospital' => $hospital,
            'state' => $hospital->getState(),
            'dispatchArea' => $hospital->getDispatchArea(),
            'departmentWasClosed' => false,
            'createdAt' => new \DateTimeImmutable($createdAt),
        ]);
    }

    private function rebuildProjection(Import $import): void
    {
        self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class)->rebuildForImport((int) $import->getId());
    }

    private function insertHospitalKpi(Hospital $hospital, string $date, int $recordsTotal, int $recordsRejected): void
    {
        self::getContainer()->get(Connection::class)->insert('kpi_daily', [
            'date' => $date,
            'hospital_id' => $hospital->getId(),
            'imports_count' => 1,
            'successful_imports_count' => 1,
            'records_total' => $recordsTotal,
            'records_processed' => $recordsTotal,
            'records_rejected' => $recordsRejected,
            'failed_imports_count' => 0,
            'created_at' => '2026-07-01 08:00:00',
        ]);
    }

    /**
     * @return list<string>
     */
    private function insightTitles(MonthlyReminderContent $content): array
    {
        return array_map(static fn (object $insight): string => $insight->title, $content->insights);
    }
}
