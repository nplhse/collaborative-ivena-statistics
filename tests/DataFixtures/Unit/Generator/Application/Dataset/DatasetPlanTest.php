<?php

declare(strict_types=1);

namespace App\Tests\DataFixtures\Unit\Generator\Application\Dataset;

use App\Allocation\Domain\Enum\HospitalTier;
use App\DataFixtures\Generator\Application\Dataset\DatasetHospitalPlan;
use App\DataFixtures\Generator\Application\Dataset\DatasetPeriod;
use App\DataFixtures\Generator\Application\Dataset\DatasetPlan;
use App\DataFixtures\Generator\Application\Dataset\DatasetRequest;
use App\DataFixtures\Generator\Application\Dataset\HospitalPeriodData;
use App\DataFixtures\Generator\Application\Dataset\ProfileSelectionCodec;
use App\DataFixtures\Generator\Application\ProfileSelection;
use App\DataFixtures\Generator\Application\Run\GenerationRunScope;
use App\DataFixtures\Structure\Dto\StrokeUnitLevel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * The value objects of the dataset engine (#877): period, request scopes, plan, profile settings, month state.
 */
final class DatasetPlanTest extends TestCase
{
    /**
     * September 2026 stays for the CSV upload.
     */
    public function testTheDemoWindowEndsWithTheMonthBeforeLast(): void
    {
        $period = DatasetPeriod::demoDefault(new MockClock('2026-10-28 14:00:00'), 12);

        self::assertSame(['2025-09', '2026-08'], [$period->from, $period->to]);
        self::assertCount(12, $period->months());
    }

    public function testTheDemoWindowEndsAtTheStartOfTheMonthAfterIt(): void
    {
        self::assertSame('2026-09-01', DatasetPeriod::demoDefault(new MockClock('2026-10-28 14:00:00'), 12)->end()->format('Y-m-d'));
    }

    #[DataProvider('lastDays')]
    public function testTheLastDayIsTheEndOfThePeriodButNeverAfterYesterday(string $today, string $lastDay): void
    {
        self::assertSame($lastDay, DatasetPeriod::demoDefault(new MockClock('2026-10-28 14:00:00'), 12)->lastDay(new \DateTimeImmutable($today))->format('Y-m-d'));
    }

    /**
     * On the first and the last day of March, a one-month window is January.
     */
    #[DataProvider('daysOfMarch')]
    public function testTheDemoWindowDoesNotDependOnTheDayOfTheMonth(string $today): void
    {
        $period = DatasetPeriod::demoDefault(new MockClock($today), 1);

        self::assertSame(['2026-01', '2026-01'], [$period->from, $period->to]);
    }

    public function testAPeriodListsItsMonthsInOrder(): void
    {
        self::assertSame(['2025-12', '2026-01', '2026-02'], DatasetPeriod::between('2025-12', '2026-02')->months());
    }

    public function testAPeriodThatEndsBeforeItStartsIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        DatasetPeriod::between('2026-02', '2026-01');
    }

    /**
     * @param list<int> $ids
     */
    #[DataProvider('invalidScopes')]
    public function testTheScopeIsExplicit(GenerationRunScope $scope, array $ids): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new DatasetRequest($scope, $ids, DatasetPeriod::between('2026-01', '2026-01'));
    }

    public function testABlockedHospitalRefusesTheRun(): void
    {
        $plan = $this->plan($this->ready(), $this->done(), $this->blocked());

        self::assertFalse($plan->isRunnable());
        self::assertSame(['Blocked: it has no owner'], $plan->runBlockers());
    }

    public function testWithoutTheBlockedHospitalsThePlanRuns(): void
    {
        self::assertTrue($this->plan($this->ready(), $this->done(), $this->blocked())->withoutBlocked()->isRunnable());
    }

    public function testTheBlockedHospitalsThatAreLeftOutAreSkipped(): void
    {
        $blocked = $this->blocked();

        self::assertSame([$blocked], $this->plan($this->ready(), $this->done(), $blocked)->withoutBlocked()->skipped);
    }

    public function testAHospitalWithEveryMonthKeptHasNoWork(): void
    {
        $ready = $this->ready();

        self::assertSame([$ready], $this->plan($ready, $this->done(), $this->blocked())->withoutBlocked()->withWork());
    }

    public function testThePlannedAllocationsAreThoseOfTheHospitalsThatRun(): void
    {
        self::assertSame(120, $this->plan($this->ready(), $this->done(), $this->blocked())->withoutBlocked()->plannedAllocations());
    }

    public function testAPlanWithNothingToGenerateRefusesTheRun(): void
    {
        self::assertStringContainsString('nothing to generate', $this->plan($this->done())->runBlockers()[0]);
    }

    public function testTheRunSettingsHoldOnlyTheSetFieldsOfAProfileSelection(): void
    {
        self::assertSame(
            ['cathlab' => false, 'stroke_unit' => StrokeUnitLevel::cases()[0]->value, 'tier' => HospitalTier::FULL->value, 'annual_volume' => 24000, 'closure_share' => 0.05],
            ProfileSelectionCodec::encode($this->selection()),
        );
    }

    public function testAProfileSelectionSurvivesTheRunSettings(): void
    {
        $settings = json_decode(json_encode(ProfileSelectionCodec::encode($this->selection()), \JSON_THROW_ON_ERROR), true, flags: \JSON_THROW_ON_ERROR);

        self::assertEquals($this->selection(), ProfileSelectionCodec::decode($settings));
    }

    public function testAWholeNumberIsAShareToo(): void
    {
        self::assertEquals(new ProfileSelection(closureShare: 0.0), ProfileSelectionCodec::decode(['closure_share' => 0]));
    }

    public function testUnknownRunSettingsAreRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        ProfileSelectionCodec::decode(['annual_volume' => 1000, 'volume' => 1]);
    }

    /**
     * A month is complete with both imports and all their rows; a killed process wrote 50 of the 90
     * allocations of February.
     */
    #[DataProvider('completeMonths')]
    public function testAMonthIsCompleteWithBothImportsAndAllTheirRows(string $month, bool $complete): void
    {
        self::assertSame($complete, $this->periodData()->isComplete($month));
    }

    /**
     * An incomplete month is replaced, not projected.
     *
     * @param array<string, int>|null $imports
     */
    #[DataProvider('unprojectedMonths')]
    public function testOnlyACompleteMonthHasImportsToProject(string $month, ?array $imports): void
    {
        self::assertSame($imports, $this->periodData()->unprojected($month));
    }

    public function testListsTheMonthsWithRealData(): void
    {
        self::assertSame(['2026-03'], $this->periodData()->realMonths());
    }

    public function testListsTheSeedsOfAMonth(): void
    {
        self::assertSame([740], $this->periodData()->seeds('2026-01'));
    }

    public function testListsTheMonthsAndImportsOfTheScenarios(): void
    {
        $data = $this->periodData();

        self::assertSame(['2026-01', '2026-02'], $data->scenarioMonths());
        self::assertSame([20, 21], $data->scenarioImportIds());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function lastDays(): iterable
    {
        yield 'after the period' => ['2026-10-27', '2026-08-31'];
        yield 'inside the period' => ['2026-08-15 10:00', '2026-08-15'];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function daysOfMarch(): iterable
    {
        yield 'first day' => ['2026-03-01'];
        yield 'last day' => ['2026-03-31'];
    }

    /**
     * @return iterable<string, array{GenerationRunScope, list<int>}>
     */
    public static function invalidScopes(): iterable
    {
        yield 'one without a hospital' => [GenerationRunScope::One, []];
        yield 'one with two' => [GenerationRunScope::One, [1, 2]];
        yield 'selected without a hospital' => [GenerationRunScope::Selected, []];
        yield 'all with hospitals' => [GenerationRunScope::AllParticipating, [1]];
        yield 'a hospital twice' => [GenerationRunScope::Selected, [1, 1]];
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function completeMonths(): iterable
    {
        yield 'both imports with all rows' => ['2026-01', true];
        yield 'allocations with missing rows' => ['2026-02', false];
        yield 'no closure import' => ['2026-05', false];
        yield 'no import' => ['2026-06', false];
    }

    /**
     * @return iterable<string, array{string, array<string, int>|null}>
     */
    public static function unprojectedMonths(): iterable
    {
        yield 'a complete month' => ['2026-01', ['allocations' => 10, 'closures' => 11]];
        yield 'a projected month' => ['2026-04', null];
        yield 'an incomplete month' => ['2026-02', null];
    }

    private function selection(): ProfileSelection
    {
        return new ProfileSelection(cathlab: false, strokeUnit: StrokeUnitLevel::cases()[0], tier: HospitalTier::FULL, annualVolume: 24000, closureShare: 0.05);
    }

    private function plan(DatasetHospitalPlan ...$hospitals): DatasetPlan
    {
        $request = new DatasetRequest(GenerationRunScope::Selected, [1, 2, 3], DatasetPeriod::between('2026-01', '2026-02'));

        return new DatasetPlan($request, 740, 'defaults', new \DateTimeImmutable('2026-02-28'), [], array_values($hospitals));
    }

    private function ready(): DatasetHospitalPlan
    {
        return new DatasetHospitalPlan(1, 'Ready', [], generate: ['2026-01', '2026-02'], plannedAllocations: 120);
    }

    private function done(): DatasetHospitalPlan
    {
        return new DatasetHospitalPlan(2, 'Done', [], keep: ['2026-01', '2026-02']);
    }

    private function blocked(): DatasetHospitalPlan
    {
        return new DatasetHospitalPlan(3, 'Blocked', ['it has no owner'], generate: ['2026-01']);
    }

    private function periodData(): HospitalPeriodData
    {
        $allocations = ['id' => 10, 'type' => 'allocations', 'seed' => 740, 'row_count' => 90, 'rows' => 90, 'projected' => false];
        $closures = ['id' => 11, 'type' => 'closures', 'seed' => 740, 'row_count' => 4, 'rows' => 4, 'projected' => false];

        return new HospitalPeriodData(
            real: ['2026-03' => [99]],
            generated: [
                '2026-01' => [$allocations, $closures],
                '2026-02' => [['rows' => 50] + $allocations, $closures],
                '2026-04' => [['projected' => true] + $allocations, $closures],
                '2026-05' => [$allocations],
            ],
            scenarios: [['id' => 20, 'months' => ['2026-02']], ['id' => 21, 'months' => ['2026-01', '2026-02']]],
        );
    }
}
