<?php

declare(strict_types=1);

namespace App\Import\Application\Mapping;

use App\Import\Application\ShortName\ShortNameRowCheck;
use App\Import\Application\Structure\TornClosureRecord;

final class ClosureHospitalGuard
{
    /**
     * @param iterable<array<string, string>> $rows
     *
     * @return list<string> first-seen non-empty short names
     */
    public function distinctShortNames(iterable $rows): array
    {
        $seen = [];
        $ordered = [];

        foreach ($rows as $row) {
            $raw = $row['krankenhaus_kurzname'] ?? null;
            if (!\is_string($raw) || TornClosureRecord::isPiece($row)) {
                continue;
            }

            $display = trim($raw);
            $key = $this->normalize($display);
            if ('' === $key || isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $ordered[] = $display;
        }

        return $ordered;
    }

    /**
     * @param array<int, string> $hospitalNames      hospital id => catalog name
     * @param list<string>       $distinctShortNames
     * @param bool               $hospitalOverride   development-only override of a single file label (#878)
     */
    public function profile(int $selectedHospitalId, array $hospitalNames, array $distinctShortNames, ShortNameRowCheck $shortNames, bool $hospitalOverride = false): ClosureHospitalProfile
    {
        if (!isset($hospitalNames[$selectedHospitalId])) {
            throw new \InvalidArgumentException('Selected hospital is missing from the catalog.');
        }

        $selectedDisplay = $hospitalNames[$selectedHospitalId];

        $displays = [];
        foreach ($distinctShortNames as $shortName) {
            $display = trim($shortName);
            $key = $this->normalize($display);
            if ('' !== $key) {
                $displays[$key] ??= $display;
            }
        }

        $single = 1 === \count($displays) ? array_first($displays) : null;
        $differingFileLabel = null !== $single && $this->normalize($single) !== $this->normalize($selectedDisplay) ? $single : null;

        // The override stores a single-label file on the selected hospital; several labels are still checked (#878).
        $overridden = $hospitalOverride && null !== $single;

        return new ClosureHospitalProfile(
            selectedHospitalId: $selectedHospitalId,
            selectedDisplayName: $selectedDisplay,
            differingFileLabel: $differingFileLabel,
            checkRows: !$overridden,
            hospitalOverride: $hospitalOverride,
            overriddenFileLabel: $overridden && null !== $shortNames->otherHospitalOfName($single) ? $single : null,
        );
    }

    private function normalize(?string $value): string
    {
        $value = mb_strtolower(trim((string) $value), 'UTF-8');
        $collapsed = preg_replace('/\s+/', ' ', $value);

        return $collapsed ?? $value;
    }
}
