<?php

declare(strict_types=1);

namespace App\Import\Application\ShortName;

use App\Allocation\Domain\Entity\HospitalShortName;
use App\Import\Domain\ValueObject\ImportShortNameReport;

/**
 * Checks the IVENA short name of each row of one allocation or closure run against the stored short names (#2647,
 * #2669, ADR 055).
 *
 * A row whose short name belongs to another hospital is not imported. A row with the selected hospital's short name,
 * an unknown or unassigned short name, or no short name is imported; unknown names are counted for the report. An
 * empty name is left to the row validation, which rejects it.
 */
final class ShortNameRowCheck
{
    public const string COLUMN = 'krankenhaus_kurzname';

    /** @var array<int, int> */
    private array $otherHospitalRows = [];

    /** @var array<string, array{name: string, rows: int}> keyed by normalized name */
    private array $unknownNames = [];

    /**
     * @param array<string, int|null> $hospitalByName normalized short name => hospital id, null when unassigned
     */
    public function __construct(
        private readonly int $hospitalId,
        private readonly array $hospitalByName,
    ) {
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return int|null the id of the other hospital the row belongs to, or null when the row is imported
     */
    public function otherHospitalOf(array $row): ?int
    {
        $value = $row[self::COLUMN] ?? null;
        $name = \is_string($value) ? trim($value) : '';
        if ('' === $name) {
            return null;
        }

        $key = HospitalShortName::normalize($name);
        $owner = $this->hospitalByName[$key] ?? null;
        if ($owner === $this->hospitalId) {
            return null;
        }

        if (null === $owner) {
            $this->unknownNames[$key] ??= ['name' => $name, 'rows' => 0];
            ++$this->unknownNames[$key]['rows'];

            return null;
        }

        $this->otherHospitalRows[$owner] = ($this->otherHospitalRows[$owner] ?? 0) + 1;

        return $owner;
    }

    /** The other hospital this short name belongs to, or null; counts nothing (#2669). */
    public function otherHospitalOfName(string $name): ?int
    {
        $owner = $this->hospitalByName[HospitalShortName::normalize(trim($name))] ?? null;

        return $owner === $this->hospitalId ? null : $owner;
    }

    public function report(): ImportShortNameReport
    {
        $otherHospitalRows = $this->otherHospitalRows;
        arsort($otherHospitalRows);
        $unknown = [];
        foreach ($this->unknownNames as $entry) {
            $unknown[$entry['name']] = $entry['rows'];
        }
        arsort($unknown);

        return new ImportShortNameReport($otherHospitalRows, $unknown);
    }
}
