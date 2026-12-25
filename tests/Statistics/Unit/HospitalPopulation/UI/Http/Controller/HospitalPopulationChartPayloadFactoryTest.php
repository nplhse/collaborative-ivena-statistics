<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\HospitalPopulation\UI\Http\Controller;

use App\Statistics\HospitalPopulation\Application\DescriptiveStatisticsCalculator;
use App\Statistics\HospitalPopulation\Application\DTO\AllocationBasisSummary;
use App\Statistics\HospitalPopulation\Application\DTO\AllocationCrossTable;
use App\Statistics\HospitalPopulation\Application\DTO\AllocationGroupStats;
use App\Statistics\HospitalPopulation\Application\DTO\BedsCategoryBoxPlotRow;
use App\Statistics\HospitalPopulation\Application\DTO\DescriptiveStats;
use App\Statistics\HospitalPopulation\Application\DTO\HospitalPopulationAllocationsResult;
use App\Statistics\HospitalPopulation\Application\DTO\HospitalPopulationBedsResult;
use App\Statistics\HospitalPopulation\UI\Http\Controller\HospitalPopulationChartPayloadFactory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\IdentityTranslator;

final class HospitalPopulationChartPayloadFactoryTest extends TestCase
{
    private HospitalPopulationChartPayloadFactory $factory;

    protected function setUp(): void
    {
        $this->factory = new HospitalPopulationChartPayloadFactory(new IdentityTranslator());
    }

    public function testBuildsSeparateCareLevelAndLocationBoxPlotPayloads(): void
    {
        $calculator = new DescriptiveStatisticsCalculator();
        $careLevelRows = [
            new BedsCategoryBoxPlotRow('Basic', 'Basic', $calculator->calculate([100, 200]), $calculator->calculate([100])),
            new BedsCategoryBoxPlotRow('Full', 'Full', $calculator->calculate([500]), $calculator->calculate([500])),
        ];
        $locationRows = [
            new BedsCategoryBoxPlotRow('Urban', 'Urban', $calculator->calculate([100]), $calculator->calculate([100])),
            new BedsCategoryBoxPlotRow('Rural', 'Rural', $calculator->calculate([500]), $calculator->calculate([500])),
        ];

        $payload = $this->factory->createBeds($this->bedsResult($careLevelRows, $locationRows));

        self::assertArrayHasKey('bedsBoxPlotByCareLevel', $payload);
        self::assertArrayHasKey('bedsBoxPlotByLocation', $payload);
        self::assertArrayHasKey('population', $payload['bedsBoxPlotByCareLevel']);
        self::assertArrayHasKey('participants', $payload['bedsBoxPlotByCareLevel']);
        self::assertCount(1, $payload['bedsBoxPlotByCareLevel']['population']['series']);
        self::assertCount(1, $payload['bedsBoxPlotByCareLevel']['participants']['series']);
        self::assertSame('stats.hospital_population.table.population', $payload['bedsBoxPlotByCareLevel']['population']['series'][0]['name']);
        self::assertSame('stats.hospital_population.table.participants', $payload['bedsBoxPlotByCareLevel']['participants']['series'][0]['name']);
        self::assertSame('Basic', $payload['bedsBoxPlotByCareLevel']['population']['series'][0]['data'][0]['x']);
        self::assertSame(100.0, $payload['bedsBoxPlotByCareLevel']['population']['series'][0]['data'][0]['y'][0]);
        self::assertSame(200.0, $payload['bedsBoxPlotByCareLevel']['population']['series'][0]['data'][0]['y'][4]);
        self::assertSame('Basic', $payload['bedsBoxPlotByCareLevel']['participants']['series'][0]['data'][0]['x']);
        self::assertSame('Urban', $payload['bedsBoxPlotByLocation']['population']['series'][0]['data'][0]['x']);
        self::assertSame('Rural', $payload['bedsBoxPlotByLocation']['population']['series'][0]['data'][1]['x']);
    }

    public function testBuildsAllocationCategoryBarPayloads(): void
    {
        $payload = $this->factory->createAllocations(new HospitalPopulationAllocationsResult(
            allocationBasis: new AllocationBasisSummary(
                bySize: [],
                byTier: [],
                byLocation: [],
                sizeByTierCrossTable: new AllocationCrossTable([], []),
                locationByTierCrossTable: new AllocationCrossTable([], []),
            ),
        ));

        self::assertArrayHasKey('allocationByTier', $payload);
        self::assertArrayHasKey('allocationBySize', $payload);
        self::assertArrayHasKey('allocationByLocation', $payload);
        self::assertSame([], $payload['allocationByTier']['categories']);
    }

    public function testHiddenAllocationGroupsCarryNullAndTheirText(): void
    {
        $payload = $this->factory->createAllocations(new HospitalPopulationAllocationsResult(
            allocationBasis: new AllocationBasisSummary(
                bySize: [
                    new AllocationGroupStats('Small', 'Small', 60, 25.0, 3, 20.0, 20.0),
                    new AllocationGroupStats('Large', 'Large', null, null, null, null, null, '< 3 hospitals'),
                ],
                byTier: [],
                byLocation: [],
                sizeByTierCrossTable: new AllocationCrossTable([], []),
                locationByTierCrossTable: new AllocationCrossTable([], []),
            ),
        ));

        self::assertSame(['Small', 'Large'], $payload['allocationBySize']['categories']);
        self::assertSame('stats.hospital_population.allocation.chart_by_size', $payload['allocationBySize']['series'][0]['name']);
        self::assertSame([60, null], $payload['allocationBySize']['series'][0]['data']);
        self::assertSame([null, '< 3 hospitals'], $payload['allocationBySize']['suppressedLabels']);
    }

    /**
     * @param list<BedsCategoryBoxPlotRow> $careLevelRows
     * @param list<BedsCategoryBoxPlotRow> $locationRows
     */
    private function bedsResult(array $careLevelRows, array $locationRows): HospitalPopulationBedsResult
    {
        $emptyStats = new DescriptiveStats(0, null, null, null, null, null, null, null, null, null, null);

        return new HospitalPopulationBedsResult(
            bedsPopulation: $emptyStats,
            bedsParticipants: $emptyStats,
            bedsBoxPlotByCareLevel: $careLevelRows,
            bedsBoxPlotByLocation: $locationRows,
        );
    }
}
