<?php

declare(strict_types=1);

namespace App\Statistics\HospitalPopulation\Application;

use App\Allocation\Domain\Enum\HospitalLocation;
use App\Allocation\Domain\Enum\HospitalSize;
use App\Allocation\Domain\Enum\HospitalTier;
use App\Statistics\Application\CellSuppression\CellSuppression;
use App\Statistics\Application\CellSuppression\CellSuppressionLabel;
use App\Statistics\Application\CellSuppression\CellSuppressionReason;
use App\Statistics\Application\ScopePrivacyPolicy;
use App\Statistics\HospitalPopulation\Application\DTO\AllocationBasisSummary;
use App\Statistics\HospitalPopulation\Application\DTO\AllocationCrossTable;
use App\Statistics\HospitalPopulation\Application\DTO\AllocationCrossTableCell;
use App\Statistics\HospitalPopulation\Application\DTO\AllocationCrossTableColumn;
use App\Statistics\HospitalPopulation\Application\DTO\AllocationCrossTableRow;
use App\Statistics\HospitalPopulation\Application\DTO\AllocationGroupStats;
use App\Statistics\HospitalPopulation\Application\DTO\HospitalPopulationSnapshot;

/**
 * Allocation volumes of the participating hospitals by size, tier and location, and as cross tables.
 *
 * For viewers who are not administrators the hospital rule of the small-cell rule applies (#1858, #2519), as for the
 * hospitals data source of the Analysis Explorer: a group or cell needs at least three hospitals, at least two of them
 * foreign, unless it contains only the viewer's own hospitals. The groups of one dimension add up to the total, and the
 * cells of a cross-table row or column add up to their group, so these are checked together
 * ({@see CellSuppression::partitions()}). A hidden group or cell has no total, share, hospital count, mean or median.
 * The median per hospital also needs ScopePrivacyPolicy::MIN_HOSPITALS_FOR_LOCATION_MEASURES hospitals (#2821).
 */
final readonly class AllocationBasisSummaryCalculator
{
    private const string TOTAL_KEY = 'total';

    public function __construct(
        private DescriptiveStatisticsCalculator $descriptiveStatisticsCalculator,
        private CellSuppressionLabel $cellSuppressionLabel,
        private HospitalCategoryLabels $labels,
    ) {
    }

    /**
     * @param list<HospitalPopulationSnapshot> $snapshots
     * @param list<int>|null                   $ownHospitalIds the viewer's own hospitals, null when no cell is hidden
     */
    public function calculate(array $snapshots, ?array $ownHospitalIds): AllocationBasisSummary
    {
        $participants = array_values(array_filter(
            $snapshots,
            static fn (HospitalPopulationSnapshot $snapshot): bool => $snapshot->hasAllocations && $snapshot->allocationCount > 0,
        ));

        $totalAllocations = array_sum(array_map(
            static fn (HospitalPopulationSnapshot $snapshot): int => $snapshot->allocationCount,
            $participants,
        ));

        $sizeKeys = array_map(static fn (HospitalSize $size): string => $size->value, HospitalSize::cases());
        $tierKeys = array_map(static fn (HospitalTier $tier): string => $tier->value, HospitalTier::cases());
        $locationKeys = array_map(static fn (HospitalLocation $location): string => $location->value, HospitalLocation::cases());

        $size = static fn (HospitalPopulationSnapshot $snapshot): string => $snapshot->size->value;
        $tier = static fn (HospitalPopulationSnapshot $snapshot): ?string => $snapshot->careLevel?->value;
        $location = static fn (HospitalPopulationSnapshot $snapshot): string => $snapshot->urbanity->value;

        $bySize = $this->group($participants, $size, $sizeKeys);
        $byTier = $this->group($participants, $tier, $tierKeys);
        $byLocation = $this->group($participants, $location, $locationKeys);
        $sizeByTier = $this->crossGroup($participants, $size, $tier, $sizeKeys, $tierKeys);
        $locationByTier = $this->crossGroup($participants, $location, $tier, $locationKeys, $tierKeys);

        $hidden = null === $ownHospitalIds ? [] : $this->hiddenCells(
            $participants,
            ['size' => $bySize, 'tier' => $byTier, 'location' => $byLocation],
            ['size_tier' => [$sizeByTier, 'size', 'tier'], 'location_tier' => [$locationByTier, 'location', 'tier']],
            $ownHospitalIds,
        );

        return new AllocationBasisSummary(
            bySize: $this->groupRows($bySize, 'size', $this->labels->size(...), $totalAllocations, $hidden, null !== $ownHospitalIds),
            byTier: $this->groupRows($byTier, 'tier', $this->labels->tier(...), $totalAllocations, $hidden, null !== $ownHospitalIds),
            byLocation: $this->groupRows($byLocation, 'location', $this->labels->location(...), $totalAllocations, $hidden, null !== $ownHospitalIds),
            sizeByTierCrossTable: $this->crossTable($sizeByTier, 'size_tier', $this->labels->size(...), $tierKeys, $totalAllocations, $hidden),
            locationByTierCrossTable: $this->crossTable($locationByTier, 'location_tier', $this->labels->location(...), $tierKeys, $totalAllocations, $hidden),
        );
    }

    /**
     * @param list<HospitalPopulationSnapshot>              $participants
     * @param callable(HospitalPopulationSnapshot): ?string $keyResolver
     * @param list<string>                                  $orderedKeys
     *
     * @return array<string, list<HospitalPopulationSnapshot>> participants by key, in the order of the keys
     */
    private function group(array $participants, callable $keyResolver, array $orderedKeys): array
    {
        $groups = array_fill_keys($orderedKeys, []);
        foreach ($participants as $participant) {
            $key = $keyResolver($participant);
            if (null !== $key && isset($groups[$key])) {
                $groups[$key][] = $participant;
            }
        }

        return $groups;
    }

    /**
     * @param list<HospitalPopulationSnapshot>              $participants
     * @param callable(HospitalPopulationSnapshot): string  $rowKeyResolver
     * @param callable(HospitalPopulationSnapshot): ?string $columnKeyResolver
     * @param list<string>                                  $rowKeys
     * @param list<string>                                  $columnKeys
     *
     * @return array<string, array<string, list<HospitalPopulationSnapshot>>> participants by row and column key
     */
    private function crossGroup(
        array $participants,
        callable $rowKeyResolver,
        callable $columnKeyResolver,
        array $rowKeys,
        array $columnKeys,
    ): array {
        $cells = [];
        foreach ($rowKeys as $rowKey) {
            $cells[$rowKey] = $this->group(
                array_values(array_filter(
                    $participants,
                    static fn (HospitalPopulationSnapshot $participant): bool => $rowKeyResolver($participant) === $rowKey,
                )),
                $columnKeyResolver,
                $columnKeys,
            );
        }

        return $cells;
    }

    /**
     * The groups of each dimension with the total, and every row and every column of a cross table with the group it
     * adds up to, are partitions.
     *
     * @param list<HospitalPopulationSnapshot>                                                                     $participants
     * @param array<string, array<string, list<HospitalPopulationSnapshot>>>                                       $groups         by dimension
     * @param array<string, array{array<string, array<string, list<HospitalPopulationSnapshot>>>, string, string}> $crossTables    by name: cells, row dimension, column dimension
     * @param list<int>                                                                                            $ownHospitalIds
     *
     * @return array<string, CellSuppressionReason> hidden cells only
     */
    private function hiddenCells(array $participants, array $groups, array $crossTables, array $ownHospitalIds): array
    {
        $cells = [self::TOTAL_KEY => $this->cell($participants)];
        $partitions = [];

        foreach ($groups as $dimension => $dimensionGroups) {
            $partition = [self::TOTAL_KEY];
            foreach ($dimensionGroups as $key => $members) {
                $cells[$this->key($dimension, $key)] = $this->cell($members);
                $partition[] = $this->key($dimension, $key);
            }
            $partitions[] = $partition;
        }

        foreach ($crossTables as $name => [$crossCells, $rowDimension, $columnDimension]) {
            $columns = [];
            foreach ($crossCells as $rowKey => $row) {
                $rowPartition = [$this->key($rowDimension, $rowKey)];
                foreach ($row as $columnKey => $members) {
                    $cellKey = $this->key($name, $rowKey, $columnKey);
                    $cells[$cellKey] = $this->cell($members);
                    $rowPartition[] = $cellKey;
                    $columns[$columnKey][] = $cellKey;
                }
                $partitions[] = $rowPartition;
            }
            foreach ($columns as $columnKey => $cellKeys) {
                $partitions[] = [$this->key($columnDimension, (string) $columnKey), ...$cellKeys];
            }
        }

        return CellSuppression::partitions($cells, $partitions, $ownHospitalIds, hospitalsOnly: true);
    }

    /**
     * @param list<HospitalPopulationSnapshot> $members
     *
     * @return array{cases: int, hospitalIds: list<int>}
     */
    private function cell(array $members): array
    {
        return [
            'cases' => array_sum(array_map(static fn (HospitalPopulationSnapshot $member): int => $member->allocationCount, $members)),
            'hospitalIds' => array_map(static fn (HospitalPopulationSnapshot $member): int => $member->id, $members),
        ];
    }

    private function key(string ...$parts): string
    {
        return implode('|', $parts);
    }

    /**
     * @param array<string, list<HospitalPopulationSnapshot>> $groups
     * @param callable(string): string                        $labelResolver
     * @param array<string, CellSuppressionReason>            $hidden
     *
     * @return list<AllocationGroupStats>
     */
    private function groupRows(array $groups, string $dimension, callable $labelResolver, int $totalAllocations, array $hidden, bool $protectMedian): array
    {
        $rows = [];
        foreach ($groups as $key => $members) {
            $reason = $hidden[$this->key($dimension, $key)] ?? null;
            if ($reason instanceof CellSuppressionReason) {
                $rows[] = new AllocationGroupStats(
                    key: $key,
                    label: $labelResolver($key),
                    totalAllocations: null,
                    sharePercent: null,
                    hospitalCount: null,
                    meanPerHospital: null,
                    medianPerHospital: null,
                    suppressionLabel: $this->cellSuppressionLabel->label($reason),
                );
                continue;
            }

            $groupTotal = $this->cell($members)['cases'];
            $stats = $this->descriptiveStatisticsCalculator->calculate($this->allocationCounts($members));

            $rows[] = new AllocationGroupStats(
                key: $key,
                label: $labelResolver($key),
                totalAllocations: $groupTotal,
                sharePercent: $this->sharePercent($groupTotal, $totalAllocations),
                hospitalCount: $stats->count,
                meanPerHospital: $stats->mean,
                medianPerHospital: $protectMedian && $stats->count < ScopePrivacyPolicy::MIN_HOSPITALS_FOR_LOCATION_MEASURES ? null : $stats->median,
            );
        }

        return $rows;
    }

    /**
     * @param array<string, array<string, list<HospitalPopulationSnapshot>>> $crossCells
     * @param callable(string): string                                       $rowLabelResolver
     * @param list<string>                                                   $columnKeys
     * @param array<string, CellSuppressionReason>                           $hidden
     */
    private function crossTable(array $crossCells, string $name, callable $rowLabelResolver, array $columnKeys, int $totalAllocations, array $hidden): AllocationCrossTable
    {
        $columns = array_map(
            fn (string $key): AllocationCrossTableColumn => new AllocationCrossTableColumn(key: $key, label: $this->labels->tier($key)),
            $columnKeys,
        );

        $rows = [];
        foreach ($crossCells as $rowKey => $row) {
            $cells = [];
            foreach ($row as $columnKey => $members) {
                $reason = $hidden[$this->key($name, $rowKey, $columnKey)] ?? null;
                if ($reason instanceof CellSuppressionReason) {
                    $cells[] = new AllocationCrossTableCell(
                        totalAllocations: null,
                        hospitalCount: null,
                        meanPerHospital: null,
                        sharePercent: null,
                        suppressionLabel: $this->cellSuppressionLabel->label($reason),
                    );
                    continue;
                }

                $cellTotal = $this->cell($members)['cases'];
                $stats = $this->descriptiveStatisticsCalculator->calculate($this->allocationCounts($members));

                $cells[] = new AllocationCrossTableCell(
                    totalAllocations: $cellTotal,
                    hospitalCount: $stats->count,
                    meanPerHospital: $stats->mean,
                    sharePercent: $this->sharePercent($cellTotal, $totalAllocations),
                );
            }

            $rows[] = new AllocationCrossTableRow(key: $rowKey, label: $rowLabelResolver($rowKey), cells: $cells);
        }

        return new AllocationCrossTable(columns: $columns, rows: $rows);
    }

    /**
     * @param list<HospitalPopulationSnapshot> $members
     *
     * @return list<int>
     */
    private function allocationCounts(array $members): array
    {
        return array_map(static fn (HospitalPopulationSnapshot $member): int => $member->allocationCount, $members);
    }

    private function sharePercent(int $value, int $total): float
    {
        if ($total <= 0) {
            return 0.0;
        }

        return ((float) $value / (float) $total) * 100.0;
    }
}
