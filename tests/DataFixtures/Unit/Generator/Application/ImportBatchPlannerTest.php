<?php

declare(strict_types=1);

namespace App\Tests\DataFixtures\Unit\Generator\Application;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Enum\HospitalSize;
use App\DataFixtures\FixtureVolume;
use App\DataFixtures\Generator\Application\HospitalProfile;
use App\DataFixtures\Generator\Application\ImportBatch;
use App\DataFixtures\Generator\Application\ImportBatchPlanner;
use App\DataFixtures\Generator\Infrastructure\Random\RandomStreams;
use App\DataFixtures\Structure\Dto\HospitalResources;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

final class ImportBatchPlannerTest extends TestCase
{
    public function testOneImportPerHospitalAndMonthOverWholeMonths(): void
    {
        $batches = $this->plan(scale: 1.0);

        // 1 Oct 2025 … 31 Oct 2026 (13 months) for two participating hospitals; the third does not take part.
        self::assertCount(26, $batches);
        self::assertSame('IVENA allocations 2025-10', $batches[0]->importName);
        self::assertSame('2025-10', $batches[0]->month);
        self::assertSame('2025-10-01', array_key_first($batches[0]->dailyCounts));
        self::assertCount(31, $batches[0]->dailyCounts);
        self::assertSame('IVENA allocations 2026-10', $batches[12]->importName);
    }

    /**
     * 1 Oct 2025 … 31 Oct 2026 are 396 days.
     */
    #[DataProvider('dailyRates')]
    public function testDailyCountsFollowTheHospitalSize(string $hospital, float $perDay, float $tolerance): void
    {
        self::assertEqualsWithDelta($perDay * 396, $this->total($this->plan(scale: 1.0), $hospital), $perDay * 396 * $tolerance);
    }

    public function testTotalsAreNotRoundNumbers(): void
    {
        $batches = $this->plan(scale: 1.0);

        self::assertNotSame(0, ($this->total($batches, 'Großklinikum') + $this->total($batches, 'Landkrankenhaus')) % 100);
    }

    public function testThereAreFewerAllocationsOnSundaysThanOnMondays(): void
    {
        $byWeekday = [];
        foreach ($this->counts($this->plan(scale: 1.0), 'Großklinikum') as $day => $count) {
            $byWeekday[new \DateTimeImmutable($day)->format('N')][] = $count;
        }

        self::assertLessThan(array_sum($byWeekday['1']) / \count($byWeekday['1']), array_sum($byWeekday['7']) / \count($byWeekday['7']));
    }

    /**
     * A profile replaces the preset rate of the size: 40 a day times a volume factor of 1.5 gives 60.
     * January 2026: the weekday factors average 0.99, the month factor is 1.06, together 1.05.
     */
    public function testTheVolumeFactorOfTheProfileScalesThePresetRate(): void
    {
        $batch = $this->january($this->volume(0.0), new HospitalProfile('urban-full', new HospitalResources(), 0.1, size: 'Large', volumeFactor: 1.5));

        self::assertEqualsWithDelta(60 * 31 * 1.05, array_sum($batch->dailyCounts), 60 * 31 * 0.05);
    }

    /**
     * An explicit annual volume of 7,300 gives 20 a day, whatever the preset rate, factor and scale are.
     */
    public function testAnExplicitAnnualVolumeOfTheProfileReplacesTheRate(): void
    {
        $batch = $this->january($this->volume(0.0, scale: 0.5), new HospitalProfile('urban-full', new HospitalResources(), 0.1, size: 'Large', volumeFactor: 1.5, annualVolume: 7300));

        self::assertEqualsWithDelta(20 * 31 * 1.05, array_sum($batch->dailyCounts), 20 * 31 * 0.08);
    }

    public function testTheSameSeedGivesTheSameDailyCounts(): void
    {
        self::assertSame($this->dailyCounts($this->plan(scale: 1.0)), $this->dailyCounts($this->plan(scale: 1.0)));
    }

    public function testAnotherSeedGivesOtherDailyCounts(): void
    {
        self::assertNotSame($this->dailyCounts($this->plan(scale: 1.0)), $this->dailyCounts($this->plan(scale: 1.0, seed: 741)));
    }

    public function testAHospitalGetsTheSameCountsWithOrWithoutOtherHospitals(): void
    {
        $large = $this->hospital('Großklinikum', HospitalSize::LARGE, true);
        $alone = $this->counts($this->plan(scale: 1.0, hospitals: [$large]), 'Großklinikum');
        $together = $this->counts($this->plan(scale: 1.0), 'Großklinikum');

        self::assertSame($alone, $together);
    }

    public function testAMonthGetsTheSameCountsAloneAndInsideALongerPeriod(): void
    {
        // With a trend, too: it is relative to a fixed day, not to the end of the period.
        $september = $this->plan(scale: 1.0, from: '2026-09-01', until: '2026-09-30 23:59:59', trend: 0.02);
        $year = $this->plan(scale: 1.0, trend: 0.02);

        $inYear = array_values(array_filter($year, static fn (ImportBatch $batch): bool => '2026-09' === $batch->month && 'Großklinikum' === $batch->hospital->getName()));
        $alone = array_values(array_filter($september, static fn (ImportBatch $batch): bool => 'Großklinikum' === $batch->hospital->getName()));

        self::assertCount(1, $alone);
        self::assertSame($inYear[0]->dailyCounts, $alone[0]->dailyCounts);
    }

    #[DataProvider('trendFactors')]
    public function testTheTrendIsRelativeToTheReferenceDay(float $trend, string $day, float $factor): void
    {
        self::assertEqualsWithDelta($factor, $this->volume(trend: $trend)->trendFactor(new \DateTimeImmutable($day)), 0.0005);
    }

    public function testOnTheReferenceDayTheTrendFactorIsOne(): void
    {
        self::assertSame(1.0, $this->volume(trend: 0.02)->trendFactor(new \DateTimeImmutable(FixtureVolume::TREND_REFERENCE_DAY)));
    }

    public function testWithoutATrendTheFactorIsOne(): void
    {
        self::assertSame(1.0, $this->volume(trend: 0.0)->trendFactor(new \DateTimeImmutable('2030-06-01')));
    }

    /**
     * Two years at 10 % give about 21 % more.
     */
    public function testTheTrendGrowsTheVolumeFromYearToYear(): void
    {
        $earlier = $this->total($this->plan(scale: 1.0, from: '2024-10-01', until: '2025-09-30 23:59:59', trend: 0.10), 'Großklinikum');
        $later = $this->total($this->plan(scale: 1.0, from: '2026-10-01', until: '2027-09-30 23:59:59', trend: 0.10), 'Großklinikum');

        self::assertGreaterThan($earlier * 1.15, $later);
    }

    public function testTheScaleMultipliesTheVolume(): void
    {
        $full = $this->total($this->plan(scale: 1.0), 'Großklinikum');
        $tenth = $this->total($this->plan(scale: 0.1), 'Großklinikum');

        self::assertEqualsWithDelta($full / 10, $tenth, $full / 10 * 0.1);
    }

    /**
     * @return iterable<string, array{string, float, float}>
     */
    public static function dailyRates(): iterable
    {
        yield 'about 40 a day for a large hospital' => ['Großklinikum', 40.0, 0.05];
        yield 'about 10 a day for a small hospital' => ['Landkrankenhaus', 10.0, 0.08];
    }

    /**
     * @return iterable<string, array{float, string, float}>
     */
    public static function trendFactors(): iterable
    {
        yield 'a year later' => [0.02, '2027-01-01', 1.02];
        yield 'a year earlier' => [0.02, '2025-01-01', 1 / 1.02];
    }

    private function january(FixtureVolume $volume, HospitalProfile $profile): ImportBatch
    {
        return new ImportBatchPlanner(new RandomStreams())->planMonth($volume, $this->hospital('Großklinikum', HospitalSize::LARGE, true), '2026-01', new \DateTimeImmutable('2026-01-31'), $profile);
    }

    /**
     * @param list<ImportBatch> $batches
     *
     * @return list<array<string, int>>
     */
    private function dailyCounts(array $batches): array
    {
        return array_map(static fn (ImportBatch $batch): array => $batch->dailyCounts, $batches);
    }

    private function volume(float $trend, float $scale = 1.0, int $seed = 740): FixtureVolume
    {
        return new FixtureVolume(
            profile: 'test',
            hospitals: ['Large' => 1, 'Small' => 1],
            months: 12,
            allocationsPerDay: ['Small' => 10.0, 'Medium' => 15.0, 'Large' => 40.0],
            scale: $scale,
            mciCasesPerHospitalAndYear: 0.0,
            seed: $seed,
            rebuildProjection: false,
            trendPerYear: $trend,
        );
    }

    /**
     * @param list<Hospital>|null $hospitals
     *
     * @return list<ImportBatch>
     */
    private function plan(float $scale, int $seed = 740, ?array $hospitals = null, string $from = '2025-10-01', string $until = '2026-10-31 23:59:59', float $trend = 0.0): array
    {
        return new ImportBatchPlanner(new RandomStreams())->plan(
            $this->volume($trend, $scale, $seed),
            $hospitals ?? [
                $this->hospital('Landkrankenhaus', HospitalSize::SMALL, true),
                $this->hospital('Großklinikum', HospitalSize::LARGE, true),
                $this->hospital('Nicht dabei', HospitalSize::MEDIUM, false),
            ],
            new \DateTimeImmutable($from),
            new \DateTimeImmutable($until),
        );
    }

    /**
     * @param list<ImportBatch> $batches
     *
     * @return array<string, int>
     */
    private function counts(array $batches, string $hospital): array
    {
        $counts = [];
        foreach ($batches as $batch) {
            if ($hospital === $batch->hospital->getName()) {
                $counts += $batch->dailyCounts;
            }
        }

        return $counts;
    }

    /**
     * @param list<ImportBatch> $batches
     */
    private function total(array $batches, string $hospital): int
    {
        $total = 0;
        foreach ($batches as $batch) {
            if ($hospital === $batch->hospital->getName()) {
                $total += $batch->allocationCount();
            }
        }

        return $total;
    }

    private function hospital(string $name, HospitalSize $size, bool $participating): Hospital
    {
        // Synthetic hospitals have a name-based public id; the random streams are keyed by it.
        return new Hospital()
            ->setName($name)
            ->setSize($size)
            ->setIsParticipating($participating)
            ->setPublicId(Uuid::v5(Uuid::fromString(Uuid::NAMESPACE_OID), $name));
    }
}
