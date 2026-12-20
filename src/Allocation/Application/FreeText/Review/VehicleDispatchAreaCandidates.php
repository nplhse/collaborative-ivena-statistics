<?php

declare(strict_types=1);

namespace App\Allocation\Application\FreeText\Review;

/**
 * Dispatch areas the vehicle review offers for a spelling (ADR 054): those of confirmed spellings with the same code
 * first, then those of the allocations that name the spelling.
 */
final class VehicleDispatchAreaCandidates
{
    /**
     * @param list<array{id: int, name: string, vehicles: int}>    $codeAreas       confirmed spellings of the code per area
     * @param list<array{id: int, name: string, occurrences: int}> $allocationAreas allocations naming the spelling per area
     *
     * @return list<array{id: int, name: string, vehicles: int, occurrences: int}>
     */
    public static function of(array $codeAreas, array $allocationAreas): array
    {
        $candidates = [];
        foreach ($codeAreas as $area) {
            $candidates[$area['id']] = ['id' => $area['id'], 'name' => $area['name'], 'vehicles' => $area['vehicles'], 'occurrences' => 0];
        }
        foreach ($allocationAreas as $area) {
            $candidates[$area['id']] ??= ['id' => $area['id'], 'name' => $area['name'], 'vehicles' => 0, 'occurrences' => 0];
            $candidates[$area['id']]['occurrences'] = $area['occurrences'];
        }

        return array_values($candidates);
    }
}
