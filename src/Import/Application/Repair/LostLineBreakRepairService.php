<?php

declare(strict_types=1);

namespace App\Import\Application\Repair;

use App\Import\Application\Contracts\LostLineBreakTextStoreInterface;
use App\Import\Application\Factory\RowReaderFactory;
use App\Import\Application\Service\ImportFileStorage;
use App\Import\Domain\Enum\ImportType;

/**
 * Restores line breaks that the CSV reader dropped before #1003 (#1006).
 *
 * The old reader joined the physical lines of a quoted field without a separator, so a stored value equals the correct
 * value with its line breaks removed. The service re-reads the stored source file with the current reader and, per
 * import and field, replaces each stored flattened value with its source value. Values whose flattened form belongs to
 * several source values, or that would no longer fit the column, are reported and left unchanged.
 */
final readonly class LostLineBreakRepairService
{
    /** @psalm-suppress PossiblyUnusedMethod Wired by Symfony DI. */
    public function __construct(
        private LostLineBreakTextStoreInterface $query,
        private ImportSourceFileGate $sourceFileGate,
        private ImportFileStorage $fileStorage,
        private RowReaderFactory $rowReaderFactory,
    ) {
    }

    /**
     * @return list<LostLineBreakImportReport>
     */
    public function run(?ImportType $type, ?int $importId, bool $dryRun): array
    {
        $reports = [];
        foreach ($this->query->imports($type, $importId) as $import) {
            $reports[] = $this->repairImport($import, $dryRun);
        }

        return $reports;
    }

    /**
     * The value as the reader before #1003 stored it: lines joined without a separator.
     */
    public static function flatten(string $value): string
    {
        return trim(str_replace("\n", '', $value));
    }

    /**
     * @param array{id: int, type: string, file_path: ?string, hospital: ?string} $import
     */
    private function repairImport(array $import, bool $dryRun): LostLineBreakImportReport
    {
        $status = $this->sourceFileGate->inspect($import['file_path']);
        $type = ImportType::from($import['type']);
        if (!$status->isReady() || null === $import['file_path']) {
            return new LostLineBreakImportReport($import['id'], $import['type'], $import['hospital'], $status);
        }

        $fields = LostLineBreakField::forImportType($type);
        $sourceValues = $this->sourceValuesWithBreaks($this->fileStorage->resolve($import['file_path']), $fields);

        $reports = [];
        foreach ($fields as $field) {
            $reports[] = $this->repairField($field, $import['id'], $sourceValues[$field->value], $dryRun);
        }

        return new LostLineBreakImportReport($import['id'], $import['type'], $import['hospital'], $status, $reports);
    }

    /**
     * @param list<LostLineBreakField> $fields
     *
     * @return array<string, array<string, true>> field => source values with a line break
     */
    private function sourceValuesWithBreaks(string $path, array $fields): array
    {
        $values = [];
        foreach ($fields as $field) {
            $values[$field->value] = [];
        }

        foreach ($this->rowReaderFactory->createFromCsvFile($path)->rowsAssoc() as $row) {
            foreach ($fields as $field) {
                $value = trim((string) ($row[$field->sourceKey()] ?? ''));
                if (str_contains($value, "\n")) {
                    $values[$field->value][$value] = true;
                }
            }
        }

        return $values;
    }

    /**
     * @param array<string, true> $sourceValues
     */
    private function repairField(LostLineBreakField $field, int $importId, array $sourceValues, bool $dryRun): LostLineBreakFieldReport
    {
        /** @var array<string, string|null> $byFlat flattened => source value, null when several source values flatten alike */
        $byFlat = [];
        foreach (array_keys($sourceValues) as $value) {
            $value = (string) $value;
            $flat = self::flatten($value);
            $byFlat[$flat] = \array_key_exists($flat, $byFlat) ? null : $value;
        }

        $ambiguous = 0;
        $tooLong = 0;
        /** @var array<string, string> $restore flattened => source value */
        $restore = [];
        foreach ($byFlat as $flat => $value) {
            if (null === $value) {
                ++$ambiguous;
                continue;
            }
            if (null !== $field->maxLength() && mb_strlen($value) > $field->maxLength()) {
                ++$tooLong;
                continue;
            }
            $restore[(string) $flat] = $value;
        }

        $intact = array_sum($this->query->countByValue($field, $importId, array_map(strval(...), array_keys($sourceValues))));
        $affected = $this->query->countByValue($field, $importId, array_map(strval(...), array_keys($restore)));

        $repaired = 0;
        if (!$dryRun && [] !== $affected) {
            $this->query->transactional(function () use ($field, $importId, $affected, $restore, &$repaired): void {
                foreach (array_keys($affected) as $flat) {
                    $repaired += $this->query->replace($field, $importId, $flat, $restore[$flat]);
                }
            });
        }

        return new LostLineBreakFieldReport(
            $field,
            \count($sourceValues),
            $intact,
            array_sum($affected),
            $repaired,
            $ambiguous,
            $tooLong,
        );
    }
}
