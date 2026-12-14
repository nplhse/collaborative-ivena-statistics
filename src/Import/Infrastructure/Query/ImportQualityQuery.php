<?php

declare(strict_types=1);

namespace App\Import\Infrastructure\Query;

use App\Import\Application\Analysis\DTO\ClassifiedRejectReason;
use App\Import\Application\Analysis\RejectReasonClassifier;
use App\Import\Application\DTO\Quality\ImportQualityImport;
use App\Import\Application\DTO\Quality\ImportQualityReason;
use App\Import\Application\DTO\Quality\ImportQualityReport;
use App\Import\Application\DTO\Quality\ImportQualityScope;
use App\Import\Application\DTO\Quality\ImportQualityValue;
use App\Import\Application\DTO\Quality\ImportRejectReasonCounts;
use App\Import\Application\Quality\RejectReasonFilter;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * Rejection reasons of allocation imports for the import quality page (#2113).
 *
 * Population: allocation imports with status Partial or Completed. An import belongs to the period when its
 * export period overlaps it; rejected rows belong to their import (the rows' own dates are not used, they are
 * often the rejected field). Imports without an export period are not counted.
 *
 * A field + reason is new when no import of the comparison window (export period overlapping the 90 days before
 * the period) has it; a value is new in the same way. An import whose export period overlaps both counts for both,
 * so its reasons are known and never new. With a hospital filter, both the period and the comparison window are
 * limited to that hospital.
 *
 * Messages are classified by RejectReasonClassifier, which masks values of fields that are not catalogs or codes
 * before they are counted. Rows are read in chunks of imports, never all at once. Imports whose raw data was removed
 * after the retention period (#1574) have no rejected rows left; their reasons come from the counts stored with them.
 */
final readonly class ImportQualityQuery
{
    private const int IMPORT_CHUNK = 50;

    private const string DATE_FORMAT = 'Y-m-d H:i:s';

    public function __construct(
        private Connection $connection,
        private RejectReasonClassifier $classifier,
    ) {
    }

    public function report(ImportQualityScope $scope): ImportQualityReport
    {
        $periodImports = [];
        $comparisonImportIds = [];
        foreach ($this->importRows($scope) as $row) {
            if ($row['in_period']) {
                $periodImports[$row['import']->id] = $row['import'];
            }

            if ($row['in_comparison']) {
                $comparisonImportIds[] = $row['import']->id;
            }
        }

        $knownReasons = [];
        $knownValues = [];
        foreach ($this->reasonCounts($comparisonImportIds) as $counts) {
            $knownReasons += $counts->reasons();
            $knownValues += $counts->values();
        }

        /** @var array<string, array{field: string, reason: string, rows: int, perImport: array<int, int>, hospitals: array<int, true>, values: array<string, array{value: string, masked: bool, rows: int, imports: array<int, true>, key: string}>}> $aggregated */
        $aggregated = [];
        foreach ($this->reasonCounts(array_keys($periodImports)) as $importId => $counts) {
            foreach ($counts->reasons() as $reasonKey => $reason) {
                $aggregated[$reasonKey] ??= [
                    'field' => $reason['field'],
                    'reason' => $reason['reason'],
                    'rows' => 0,
                    'perImport' => [],
                    'hospitals' => [],
                    'values' => [],
                ];
                $aggregated[$reasonKey]['rows'] += $reason['rows'];
                $aggregated[$reasonKey]['perImport'][$importId] = ($aggregated[$reasonKey]['perImport'][$importId] ?? 0) + $reason['rows'];
                $aggregated[$reasonKey]['hospitals'][$periodImports[$importId]->hospitalId] = true;
            }

            foreach ($counts->values() as $valueKey => $value) {
                $reasonKey = new ClassifiedRejectReason($value['field'], $value['reason'], $value['value'], $value['masked'])->reasonKey();
                if (!isset($aggregated[$reasonKey])) {
                    continue;
                }

                $aggregated[$reasonKey]['values'][$valueKey] ??= [
                    'value' => $value['value'],
                    'masked' => $value['masked'],
                    'rows' => 0,
                    'imports' => [],
                    'key' => $valueKey,
                ];
                $aggregated[$reasonKey]['values'][$valueKey]['rows'] += $value['rows'];
                $aggregated[$reasonKey]['values'][$valueKey]['imports'][$importId] = true;
            }
        }

        $reasons = [];
        foreach ($aggregated as $reasonKey => $item) {
            $isNewReason = !isset($knownReasons[$reasonKey]);
            $values = array_map(
                // A value is only new for a known reason; for a new reason every value is new anyway.
                static fn (array $value): ImportQualityValue => new ImportQualityValue(
                    $value['value'],
                    $value['masked'],
                    $value['rows'],
                    array_keys($value['imports']),
                    !$isNewReason && !$value['masked'] && !isset($knownValues[$value['key']]),
                ),
                array_values($item['values']),
            );
            usort($values, static fn (ImportQualityValue $a, ImportQualityValue $b): int => [$b->rows, $a->value] <=> [$a->rows, $b->value]);

            $perImport = $item['perImport'];
            arsort($perImport);

            $reasons[] = new ImportQualityReason(
                $item['field'],
                $item['reason'],
                $item['rows'],
                $perImport,
                \count($item['hospitals']),
                $isNewReason,
                $values,
            );
        }

        usort($reasons, static fn (ImportQualityReason $a, ImportQualityReason $b): int => [$b->rows, $a->field, $a->reason] <=> [$a->rows, $b->field, $b->reason]);

        return new ImportQualityReport($scope, $periodImports, $reasons);
    }

    /**
     * Imports of the period with at least one rejected row of this reason (and value), newest first.
     *
     * @return list<int>
     */
    public function importIdsWithReason(ImportQualityScope $scope, RejectReasonFilter $filter): array
    {
        $periodImportIds = [];
        foreach ($this->importRows($scope) as $row) {
            if ($row['in_period']) {
                $periodImportIds[] = $row['import']->id;
            }
        }

        return $this->matchingImportIds($periodImportIds, $filter);
    }

    /**
     * Imports of any type and status with at least one rejected row of this reason (and value), for the import
     * list filter. The caller limits the result to the imports the user may see.
     *
     * @return list<int>
     */
    public function importIdsWithRejectReason(RejectReasonFilter $filter, ?int $hospitalId = null): array
    {
        // Imports whose raw data was removed keep their reasons as counts (#1574).
        $sql = 'SELECT c.import_id FROM (
                SELECT r.import_id, i.hospital_id FROM import_reject r INNER JOIN import i ON i.id = r.import_id
                WHERE CAST(r.messages AS TEXT) LIKE :field
                UNION
                SELECT i.id, i.hospital_id FROM import i
                WHERE i.raw_data_removed_at IS NOT NULL AND CAST(i.reject_reason_counts AS TEXT) LIKE :field
            ) c';
        $parameters = ['field' => '%'.addcslashes($filter->field, '%_\\').'%'];
        $types = [];
        if (null !== $hospitalId) {
            $sql .= ' WHERE c.hospital_id = :hospitalId';
            $parameters['hospitalId'] = $hospitalId;
            $types['hospitalId'] = ParameterType::INTEGER;
        }

        $candidates = array_map(intval(...), $this->connection->fetchFirstColumn($sql.' ORDER BY c.import_id DESC', $parameters, $types));

        return $this->matchingImportIds($candidates, $filter);
    }

    /**
     * @param list<int> $importIds
     *
     * @return list<int> in the given order
     */
    private function matchingImportIds(array $importIds, RejectReasonFilter $filter): array
    {
        $counts = $this->reasonCounts($importIds);

        return array_values(array_filter($importIds, static fn (int $id): bool => isset($counts[$id]) && $counts[$id]->matches($filter)));
    }

    /**
     * Classified reject reasons of one import as counts, from its rejected rows; stored with the import when the
     * raw data retention deletes those rows (#1574).
     */
    public function reasonCountsOfImport(int $importId): ImportRejectReasonCounts
    {
        return $this->reasonCounts([$importId])[$importId] ?? new ImportRejectReasonCounts();
    }

    /**
     * Allocation imports with status Partial or Completed whose export period overlaps the period or the
     * comparison window, newest first.
     *
     * @return list<array{import: ImportQualityImport, in_period: bool, in_comparison: bool}>
     */
    private function importRows(ImportQualityScope $scope): array
    {
        $sql = <<<'SQL'
SELECT
    i.id,
    i.name,
    i.status,
    i.row_count,
    COALESCE(i.rows_passed, 0) AS rows_passed,
    COALESCE(i.rows_rejected, 0) AS rows_rejected,
    i.created_at,
    i.export_starts_at,
    i.export_ends_at,
    h.id AS hospital_id,
    h.name AS hospital_name,
    (i.export_starts_at < :untilExclusive AND i.export_ends_at >= :from) AS in_period,
    (i.export_starts_at < :from AND i.export_ends_at >= :comparisonFrom) AS in_comparison
FROM import i
INNER JOIN hospital h ON h.id = i.hospital_id
WHERE i.type = :type
  AND i.status IN (:statuses)
  AND i.export_starts_at < :untilExclusive
  AND i.export_ends_at >= :comparisonFrom
SQL;
        $parameters = [
            'type' => ImportType::ALLOCATION->value,
            'statuses' => [ImportStatus::PARTIAL->value, ImportStatus::COMPLETED->value],
            'from' => $scope->from->format(self::DATE_FORMAT),
            'untilExclusive' => $scope->untilExclusive->format(self::DATE_FORMAT),
            'comparisonFrom' => $scope->comparisonFrom()->format(self::DATE_FORMAT),
        ];
        $types = ['statuses' => ArrayParameterType::STRING];
        if (null !== $scope->hospitalId) {
            $sql .= ' AND i.hospital_id = :hospitalId';
            $parameters['hospitalId'] = $scope->hospitalId;
            $types['hospitalId'] = ParameterType::INTEGER;
        }

        $rows = [];
        foreach ($this->connection->fetchAllAssociative($sql.' ORDER BY i.created_at DESC, i.id DESC', $parameters, $types) as $row) {
            /* @var array{id: int|string, name: string, status: string, row_count: int|string, rows_passed: int|string, rows_rejected: int|string, created_at: string, export_starts_at: ?string, export_ends_at: ?string, hospital_id: int|string, hospital_name: string, in_period: bool|string, in_comparison: bool|string} $row */
            $rows[] = [
                'import' => new ImportQualityImport(
                    (int) $row['id'],
                    $row['name'],
                    (int) $row['hospital_id'],
                    $row['hospital_name'],
                    $row['status'],
                    (int) $row['row_count'],
                    (int) $row['rows_passed'],
                    (int) $row['rows_rejected'],
                    new \DateTimeImmutable($row['created_at']),
                    null === $row['export_starts_at'] ? null : new \DateTimeImmutable($row['export_starts_at']),
                    null === $row['export_ends_at'] ? null : new \DateTimeImmutable($row['export_ends_at']),
                ),
                'in_period' => $this->isTrue($row['in_period']),
                'in_comparison' => $this->isTrue($row['in_comparison']),
            ];
        }

        return $rows;
    }

    /**
     * Reject reason counts per import: stored ones for imports whose raw data was removed (#1574), counted from the
     * rejected rows for all others. Imports without rejected rows are left out.
     *
     * @param list<int> $importIds
     *
     * @return array<int, ImportRejectReasonCounts>
     */
    private function reasonCounts(array $importIds): array
    {
        $counts = [];
        $live = [];
        foreach (array_chunk($importIds, self::IMPORT_CHUNK) as $chunk) {
            $stored = $this->connection->fetchAllKeyValue(
                'SELECT id, reject_reason_counts FROM import WHERE id IN (:ids) AND raw_data_removed_at IS NOT NULL',
                ['ids' => $chunk],
                ['ids' => ArrayParameterType::INTEGER],
            );
            foreach ($chunk as $importId) {
                if (!\array_key_exists($importId, $stored)) {
                    $live[] = $importId;

                    continue;
                }

                $data = null === $stored[$importId] ? [] : json_decode((string) $stored[$importId], true, 512, JSON_THROW_ON_ERROR);
                $counts[$importId] = ImportRejectReasonCounts::fromArray(\is_array($data) ? $data : []);
            }
        }

        foreach ($this->classifiedRejects($live) as [$importId, $classified]) {
            ($counts[$importId] ??= new ImportRejectReasonCounts())->addRow($classified);
        }

        return $counts;
    }

    /**
     * Classified messages per rejected row of the given imports.
     *
     * @param list<int> $importIds
     *
     * @return iterable<array{0: int, 1: list<ClassifiedRejectReason>}>
     */
    private function classifiedRejects(array $importIds): iterable
    {
        foreach (array_chunk($importIds, self::IMPORT_CHUNK) as $chunk) {
            $result = $this->connection->executeQuery(
                'SELECT r.import_id, r.messages, r."row" FROM import_reject r WHERE r.import_id IN (:ids) ORDER BY r.id',
                ['ids' => $chunk],
                ['ids' => ArrayParameterType::INTEGER],
            );

            foreach ($result->iterateAssociative() as $reject) {
                /** @var array{import_id: int|string, messages: string, row: string} $reject */
                $messages = json_decode($reject['messages'], true, 512, JSON_THROW_ON_ERROR);
                $row = json_decode($reject['row'], true, 512, JSON_THROW_ON_ERROR);
                if (!\is_array($messages)) {
                    continue;
                }

                $classified = [];
                foreach ($messages as $message) {
                    if (!\is_string($message)) {
                        continue;
                    }

                    $reason = $this->classifier->classify($message, \is_array($row) ? $row : []);
                    if ($reason instanceof ClassifiedRejectReason) {
                        $classified[] = $reason;
                    }
                }

                yield [(int) $reject['import_id'], $classified];
            }
        }
    }

    private function isTrue(bool|string $value): bool
    {
        return true === $value || 't' === $value || '1' === $value;
    }
}
