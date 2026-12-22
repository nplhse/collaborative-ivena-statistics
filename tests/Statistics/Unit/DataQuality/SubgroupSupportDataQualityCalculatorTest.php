<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\DataQuality;

use App\Statistics\DataQuality\DataQualityLevel;
use App\Statistics\DataQuality\Dto\DataQualityHospitalSnapshot;
use App\Statistics\DataQuality\SubgroupSupportDataQualityCalculator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SubgroupSupportDataQualityCalculatorTest extends TestCase
{
    private SubgroupSupportDataQualityCalculator $calculator;

    protected function setUp(): void
    {
        $this->calculator = new SubgroupSupportDataQualityCalculator();
    }

    public function testIdentifiesWeaklySupportedCells(): void
    {
        $population = [
            new DataQualityHospitalSnapshot(1, 'Small', 'Full', 'Rural', 'A'),
            new DataQualityHospitalSnapshot(2, 'Small', 'Full', 'Rural', 'A'),
            new DataQualityHospitalSnapshot(3, 'Small', 'Full', 'Rural', 'A'),
            new DataQualityHospitalSnapshot(4, 'Large', 'Basic', 'Urban', 'B'),
        ];

        $result = $this->calculator->calculate($population, [4]);

        self::assertNotEmpty($result->weaklySupportedCells);
        self::assertLessThan(0.80, $result->supportedPopulationShare);
    }

    /**
     * @param list<int> $participantIds
     */
    #[DataProvider('provideSharesOfSupportedAssignments')]
    public function testRatesTheShareOfSupportedAssignments(array $participantIds, float $expectedShare, DataQualityLevel $expectedLevel): void
    {
        $result = $this->calculator->calculate($this->tenHospitalsInSixCells(), $participantIds);

        self::assertSame(6, $result->relevantCellsCount);
        self::assertSame($expectedShare, $result->supportedPopulationShare);
        self::assertSame($expectedShare, $result->ratedShare);
        self::assertSame($expectedLevel, $result->level);
    }

    /**
     * Ten hospitals have 20 assignments: one size cell and one urbanity cell each.
     *
     * @return iterable<string, array{list<int>, float, DataQualityLevel}>
     */
    public static function provideSharesOfSupportedAssignments(): iterable
    {
        yield 'nobody participates: 0 of 20' => [[], 0.0, DataQualityLevel::Low];
        yield 'four of six large hospitals, the minimum is five: 0 of 20' => [[1, 2, 3, 4], 0.0, DataQualityLevel::Low];
        yield 'all small and medium hospitals: 8 of 20' => [[7, 8, 9, 10], 0.4, DataQualityLevel::Low];
        yield 'five of six large hospitals: 12 of 20' => [[1, 2, 3, 4, 5], 0.6, DataQualityLevel::Medium];
        yield 'five large and both small hospitals: 16 of 20' => [[1, 2, 3, 4, 5, 7, 8], 0.8, DataQualityLevel::High];
        yield 'all: 20 of 20' => [range(1, 10), 1.0, DataQualityLevel::High];
    }

    public function testHospitalsWithoutCareLevelHaveTheirOwnCells(): void
    {
        $population = [
            ...$this->tenHospitalsInSixCells(),
            new DataQualityHospitalSnapshot(11, 'Small', null, 'Rural', 'A'),
            new DataQualityHospitalSnapshot(12, 'Small', null, 'Rural', 'A'),
        ];

        $all = $this->calculator->calculate($population, range(1, 12));
        self::assertSame(8, $all->relevantCellsCount);
        self::assertSame(1.0, $all->ratedShare);

        // 20 of 24 assignments
        $withoutUnknown = $this->calculator->calculate($population, range(1, 10));
        self::assertSame(0.8333, $withoutUnknown->ratedShare);
    }

    public function testRatesTheShareOfCellsWithFewerThanFiveCells(): void
    {
        $population = [];
        for ($i = 1; $i <= 9; ++$i) {
            $population[] = new DataQualityHospitalSnapshot($i, 'Large', 'Full', 'Urban', 'A');
        }
        $population[] = new DataQualityHospitalSnapshot(10, 'Small', 'Basic', 'Rural', 'A');

        $result = $this->calculator->calculate($population, range(1, 9));

        // 18 of 20 assignments, but only 2 of 4 cells
        self::assertSame(0.9, $result->supportedPopulationShare);
        self::assertSame(0.5, $result->ratedShare);
        self::assertSame(DataQualityLevel::Medium, $result->level);
    }

    public function testEmptyPopulationHasNoSupport(): void
    {
        $result = $this->calculator->calculate([], []);

        self::assertSame(0.0, $result->ratedShare);
        self::assertSame(DataQualityLevel::Low, $result->level);
    }

    public function testHighWhenAllRelevantCellsSupportedInNarrowScope(): void
    {
        $population = [
            new DataQualityHospitalSnapshot(1, 'Large', 'Full', 'Urban', 'A'),
            new DataQualityHospitalSnapshot(2, 'Large', 'Full', 'Urban', 'A'),
            new DataQualityHospitalSnapshot(3, 'Large', 'Full', 'Urban', 'A'),
        ];

        $result = $this->calculator->calculate($population, [1, 2, 3]);

        self::assertSame(2, $result->relevantCellsCount);
        self::assertSame(2, $result->supportedCellsCount);
        self::assertSame(1.0, $result->supportedRelevantCellShare);
        self::assertSame(DataQualityLevel::High, $result->level);
        self::assertSame([], $result->weaklySupportedCells);
    }

    /**
     * @return list<DataQualityHospitalSnapshot>
     */
    private function tenHospitalsInSixCells(): array
    {
        $population = [];
        for ($i = 1; $i <= 6; ++$i) {
            $population[] = new DataQualityHospitalSnapshot($i, 'Large', 'Full', 'Urban', 'A');
        }
        $population[] = new DataQualityHospitalSnapshot(7, 'Small', 'Basic', 'Rural', 'A');
        $population[] = new DataQualityHospitalSnapshot(8, 'Small', 'Basic', 'Rural', 'A');
        $population[] = new DataQualityHospitalSnapshot(9, 'Medium', 'Extended', 'Mixed', 'A');
        $population[] = new DataQualityHospitalSnapshot(10, 'Medium', 'Extended', 'Mixed', 'A');

        return $population;
    }
}
