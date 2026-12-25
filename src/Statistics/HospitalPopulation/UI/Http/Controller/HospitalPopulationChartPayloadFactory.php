<?php

declare(strict_types=1);

namespace App\Statistics\HospitalPopulation\UI\Http\Controller;

use App\Statistics\HospitalPopulation\Application\DTO\AllocationGroupStats;
use App\Statistics\HospitalPopulation\Application\DTO\BedsCategoryBoxPlotRow;
use App\Statistics\HospitalPopulation\Application\DTO\DescriptiveStats;
use App\Statistics\HospitalPopulation\Application\DTO\HospitalPopulationAllocationsResult;
use App\Statistics\HospitalPopulation\Application\DTO\HospitalPopulationBedsResult;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class HospitalPopulationChartPayloadFactory
{
    public function __construct(
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * @return array{
     *     bedsBoxPlotByCareLevel: array{
     *         population: array{series: list<array{name: string, type: string, data: list<array{x: string, y: list<float>}>}>},
     *         participants: array{series: list<array{name: string, type: string, data: list<array{x: string, y: list<float>}>}>}
     *     },
     *     bedsBoxPlotByLocation: array{
     *         population: array{series: list<array{name: string, type: string, data: list<array{x: string, y: list<float>}>}>},
     *         participants: array{series: list<array{name: string, type: string, data: list<array{x: string, y: list<float>}>}>}
     *     }
     * }
     */
    public function createBeds(HospitalPopulationBedsResult $result): array
    {
        return [
            'bedsBoxPlotByCareLevel' => $this->buildSplitCategoryBoxPlotPayload($result->bedsBoxPlotByCareLevel),
            'bedsBoxPlotByLocation' => $this->buildSplitCategoryBoxPlotPayload($result->bedsBoxPlotByLocation),
        ];
    }

    /**
     * @return array{
     *     allocationByTier: array{categories: list<string>, series: list<array{name: string, data: list<int|null>}>, suppressedLabels: list<string|null>},
     *     allocationBySize: array{categories: list<string>, series: list<array{name: string, data: list<int|null>}>, suppressedLabels: list<string|null>},
     *     allocationByLocation: array{categories: list<string>, series: list<array{name: string, data: list<int|null>}>, suppressedLabels: list<string|null>}
     * }
     */
    public function createAllocations(HospitalPopulationAllocationsResult $result): array
    {
        $allocationBasis = $result->allocationBasis;

        return [
            'allocationByTier' => $this->buildGroupedBarPayload($allocationBasis->byTier, 'stats.hospital_population.allocation.chart_by_tier'),
            'allocationBySize' => $this->buildGroupedBarPayload($allocationBasis->bySize, 'stats.hospital_population.allocation.chart_by_size'),
            'allocationByLocation' => $this->buildGroupedBarPayload($allocationBasis->byLocation, 'stats.hospital_population.allocation.chart_by_location'),
        ];
    }

    /**
     * Hidden groups (#2519) carry null and their text in the parallel list `suppressedLabels`.
     *
     * @param list<AllocationGroupStats> $rows
     *
     * @return array{categories: list<string>, series: list<array{name: string, data: list<int|null>}>, suppressedLabels: list<string|null>}
     */
    private function buildGroupedBarPayload(array $rows, string $labelKey): array
    {
        return [
            'categories' => array_map(static fn (AllocationGroupStats $row): string => $row->label, $rows),
            'series' => [[
                'name' => $this->translator->trans($labelKey, [], 'statistics'),
                'data' => array_map(static fn (AllocationGroupStats $row): ?int => $row->totalAllocations, $rows),
            ]],
            'suppressedLabels' => array_map(static fn (AllocationGroupStats $row): ?string => $row->suppressionLabel, $rows),
        ];
    }

    /**
     * @param list<BedsCategoryBoxPlotRow> $rows
     *
     * @return array{
     *     population: array{series: list<array{name: string, type: string, data: list<array{x: string, y: list<float>}>}>},
     *     participants: array{series: list<array{name: string, type: string, data: list<array{x: string, y: list<float>}>}>}
     * }
     */
    private function buildSplitCategoryBoxPlotPayload(array $rows): array
    {
        $populationData = [];
        $participantData = [];

        foreach ($rows as $row) {
            $populationData[] = $this->boxPlotPoint($row->label, $row->population);
            $participantData[] = $this->boxPlotPoint($row->label, $row->participants);
        }

        return [
            'population' => [
                'series' => [
                    [
                        'name' => $this->translator->trans('stats.hospital_population.table.population', [], 'statistics'),
                        'type' => 'boxPlot',
                        'data' => $populationData,
                    ],
                ],
            ],
            'participants' => [
                'series' => [
                    [
                        'name' => $this->translator->trans('stats.hospital_population.table.participants', [], 'statistics'),
                        'type' => 'boxPlot',
                        'data' => $participantData,
                    ],
                ],
            ],
        ];
    }

    /**
     * @return array{x: string, y: list<float>}
     */
    private function boxPlotPoint(string $label, DescriptiveStats $stats): array
    {
        if (0 === $stats->count) {
            return ['x' => $label, 'y' => [0.0, 0.0, 0.0, 0.0, 0.0]];
        }

        return [
            'x' => $label,
            'y' => [
                (float) ($stats->minimum ?? 0),
                (float) ($stats->p25 ?? 0),
                (float) ($stats->median ?? 0),
                (float) ($stats->p75 ?? 0),
                (float) ($stats->maximum ?? 0),
            ],
        ];
    }
}
