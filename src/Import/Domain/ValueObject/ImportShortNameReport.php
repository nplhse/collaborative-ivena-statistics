<?php

declare(strict_types=1);

namespace App\Import\Domain\ValueObject;

/**
 * What the IVENA short names of an allocation file showed in the last run (#2647, ADR 055), stored on
 * `import.short_name_report`.
 *
 * - `other_hospitals`: rows whose short name belongs to another hospital, per hospital id. These rows were not imported.
 * - `other_hospital_periods`: first and last creation day of these rows, per hospital id; only allocation imports (#3448).
 * - `unknown_names`: rows whose short name belongs to no hospital (not in the list or unassigned), per name as first
 *   seen in the file. These rows were not imported either (#3404).
 * - `assigned_name`: the only short name of the file, when the import assigned it to its hospital (#3404).
 *
 * Only hospital ids, names, counts and days; no rows.
 *
 * @psalm-type ImportShortNameReportData = array{
 *     version: int,
 *     other_hospitals: array<int|string, int>,
 *     other_hospital_periods: array<int|string, array{string, string}>,
 *     unknown_names: array<string, int>,
 *     assigned_name: string|null,
 * }
 */
final readonly class ImportShortNameReport
{
    public const int VERSION = 1;

    /**
     * @param array<int, int>                   $otherHospitalRows    hospital id => rows
     * @param array<string, int>                $unknownNameRows      name => rows
     * @param string|null                       $assignedName         name the import assigned to its hospital (#3404)
     * @param array<int, array{string, string}> $otherHospitalPeriods hospital id => first and last day (Y-m-d)
     */
    public function __construct(
        public array $otherHospitalRows = [],
        public array $unknownNameRows = [],
        public ?string $assignedName = null,
        public array $otherHospitalPeriods = [],
    ) {
    }

    /**
     * @param array<string, mixed>|null $data
     */
    public static function fromArray(?array $data): ?self
    {
        if (null === $data || self::VERSION !== ($data['version'] ?? null)) {
            return null;
        }

        $other = [];
        foreach (\is_array($data['other_hospitals'] ?? null) ? $data['other_hospitals'] : [] as $hospitalId => $rows) {
            $other[(int) $hospitalId] = (int) $rows;
        }
        $unknown = [];
        foreach (\is_array($data['unknown_names'] ?? null) ? $data['unknown_names'] : [] as $name => $rows) {
            $unknown[(string) $name] = (int) $rows;
        }

        $periods = [];
        foreach (\is_array($data['other_hospital_periods'] ?? null) ? $data['other_hospital_periods'] : [] as $hospitalId => $days) {
            if (\is_array($days) && \is_string($days[0] ?? null) && \is_string($days[1] ?? null)) {
                $periods[(int) $hospitalId] = [$days[0], $days[1]];
            }
        }

        $assignedName = $data['assigned_name'] ?? null;

        return new self($other, $unknown, \is_string($assignedName) ? $assignedName : null, $periods);
    }

    /**
     * @return ImportShortNameReportData
     */
    public function toArray(): array
    {
        return [
            'version' => self::VERSION,
            'other_hospitals' => $this->otherHospitalRows,
            'other_hospital_periods' => $this->otherHospitalPeriods,
            'unknown_names' => $this->unknownNameRows,
            'assigned_name' => $this->assignedName,
        ];
    }

    public function withoutAssignedName(): self
    {
        return new self($this->otherHospitalRows, $this->unknownNameRows, otherHospitalPeriods: $this->otherHospitalPeriods);
    }

    public function otherHospitalRowCount(): int
    {
        return array_sum($this->otherHospitalRows);
    }

    public function unknownNameRowCount(): int
    {
        return array_sum($this->unknownNameRows);
    }

    /** Whether the run skipped no row because of its short name. */
    public function isEmpty(): bool
    {
        return [] === $this->otherHospitalRows && [] === $this->unknownNameRows;
    }
}
