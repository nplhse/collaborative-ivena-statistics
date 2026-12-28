<?php

declare(strict_types=1);

namespace App\Import\Application\ShortName;

use App\Allocation\Domain\Entity\HospitalShortName;
use App\Import\Domain\ValueObject\ImportShortNameReport;

/**
 * Checks the IVENA short name of each row of one allocation or closure run against the stored short names (#2647,
 * #2669, ADR 055).
 *
 * Only a row with a short name of the selected hospital is imported. Rows of another hospital and rows with an unknown
 * or unassigned short name (#3404) are skipped and counted for the report. An empty name is left to the row
 * validation, which rejects it.
 */
final class ShortNameRowCheck
{
    public const string COLUMN = 'krankenhaus_kurzname';
    private const string CREATED_ON_COLUMN = 'datum_erstellungsdatum';

    /** @var array<int, int> */
    private array $otherHospitalRows = [];

    /** @var array<int, array{string, string}> hospital id => first and last creation day */
    private array $otherHospitalPeriods = [];

    /** @var array<string, array{name: string, rows: int}> keyed by normalized name */
    private array $unknownNames = [];

    /**
     * @param array<string, int|null> $hospitalByName normalized short name => hospital id, null when unassigned
     * @param string|null             $assignedName   name an earlier step or run assigned to the hospital (#3404)
     */
    public function __construct(
        private readonly int $hospitalId,
        private readonly array $hospitalByName,
        private readonly ?string $assignedName = null,
    ) {
    }

    /**
     * @param array<string, mixed> $row
     */
    public function skips(array $row): bool
    {
        $value = $row[self::COLUMN] ?? null;
        $name = \is_string($value) ? trim($value) : '';
        if ('' === $name) {
            return false;
        }

        $key = HospitalShortName::normalize($name);
        $owner = $this->hospitalByName[$key] ?? null;
        if ($owner === $this->hospitalId) {
            return false;
        }

        if (null === $owner) {
            $this->unknownNames[$key] ??= ['name' => $name, 'rows' => 0];
            ++$this->unknownNames[$key]['rows'];

            return true;
        }

        $this->otherHospitalRows[$owner] = ($this->otherHospitalRows[$owner] ?? 0) + 1;
        $this->extendPeriod($owner, $row[self::CREATED_ON_COLUMN] ?? null);

        return true;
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

        // The name can have been released since the import assigned it.
        $assigned = null !== $this->assignedName && $this->hospitalId === ($this->hospitalByName[HospitalShortName::normalize($this->assignedName)] ?? null);

        return new ImportShortNameReport($otherHospitalRows, $unknown, $assigned ? $this->assignedName : null, $this->otherHospitalPeriods);
    }

    private function extendPeriod(int $hospitalId, mixed $value): void
    {
        $value = \is_string($value) ? trim($value) : '';
        // The two date formats of the exports; a row with another value is rejected by its own import as well.
        $day = 1 === preg_match('/\.\d{4}$/', $value)
            ? \DateTimeImmutable::createFromFormat('!d.m.Y', $value)
            : \DateTimeImmutable::createFromFormat('!d.m.y', $value);
        if (false === $day) {
            return;
        }

        $day = $day->format('Y-m-d');
        [$first, $last] = $this->otherHospitalPeriods[$hospitalId] ?? [$day, $day];
        $this->otherHospitalPeriods[$hospitalId] = [min($first, $day), max($last, $day)];
    }
}
