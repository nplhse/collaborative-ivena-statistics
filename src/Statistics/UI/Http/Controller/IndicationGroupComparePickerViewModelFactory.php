<?php

declare(strict_types=1);

namespace App\Statistics\UI\Http\Controller;

final readonly class IndicationGroupComparePickerViewModelFactory
{
    /**
     * Group-detail presets choose side B only; A stays the current group.
     *
     * Members whose count is hidden (#1858) are not offered: "largest" and "smallest" would rank them.
     *
     * @param list<array{indicationId: int, label: string, total?: int, hidden?: bool}> $memberRows
     *
     * @return list<array{label: string, labelB: string, indicationId: int}>
     */
    public function createPresets(array $memberRows): array
    {
        $memberRows = array_values(array_filter($memberRows, static fn (array $row): bool => !($row['hidden'] ?? false)));
        if ([] === $memberRows) {
            return [];
        }

        $presets = [
            [
                'label' => 'stats.indication.group.compare_preset_top_two',
                'labelB' => $memberRows[0]['label'],
                'indicationId' => $memberRows[0]['indicationId'],
            ],
        ];

        $lastIndex = \count($memberRows) - 1;
        if ($lastIndex > 0) {
            $presets[] = [
                'label' => 'stats.indication.group.compare_preset_largest_smallest',
                'labelB' => $memberRows[$lastIndex]['label'],
                'indicationId' => $memberRows[$lastIndex]['indicationId'],
            ];
        }

        return $presets;
    }
}
