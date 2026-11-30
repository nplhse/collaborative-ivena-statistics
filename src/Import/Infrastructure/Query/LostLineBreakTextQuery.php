<?php

declare(strict_types=1);

namespace App\Import\Infrastructure\Query;

use App\Import\Application\Contracts\LostLineBreakTextStoreInterface;
use App\Import\Application\Repair\LostLineBreakField;
use App\Import\Domain\Enum\ImportType;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * Reads and rewrites the stored text fields of one import for the lost line break repair (#1006). Table and column
 * come from {@see LostLineBreakField}, never from input.
 */
final readonly class LostLineBreakTextQuery implements LostLineBreakTextStoreInterface
{
    public function __construct(private Connection $connection)
    {
    }

    /**
     * @return list<array{id: int, type: string, file_path: ?string, hospital: ?string}>
     */
    #[\Override]
    public function imports(?ImportType $type, ?int $importId): array
    {
        $types = $type instanceof ImportType ? [$type->value] : [ImportType::CLOSURE->value, ImportType::ALLOCATION->value];
        $sql = <<<'SQL'
SELECT i.id, i.type, i.file_path, h.name AS hospital
FROM import i
LEFT JOIN hospital h ON h.id = i.hospital_id
WHERE i.type IN (:types)
SQL;
        $params = ['types' => $types];
        $paramTypes = ['types' => ArrayParameterType::STRING];
        if (null !== $importId) {
            $sql .= ' AND i.id = :id';
            $params['id'] = $importId;
        }

        /** @var list<array{id: int|string, type: string, file_path: ?string, hospital: ?string}> $rows */
        $rows = $this->connection->fetchAllAssociative($sql.' ORDER BY i.id', $params, $paramTypes);

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'type' => $row['type'],
            'file_path' => $row['file_path'],
            'hospital' => $row['hospital'],
        ], $rows);
    }

    /**
     * @param list<string> $values
     *
     * @return array<string, int> stored value => number of rows of the import with that value
     */
    #[\Override]
    public function countByValue(LostLineBreakField $field, int $importId, array $values): array
    {
        if ([] === $values) {
            return [];
        }

        $counts = [];
        foreach (array_chunk($values, 500) as $chunk) {
            $rows = $this->connection->fetchAllAssociative(
                \sprintf(
                    'SELECT %1$s AS value, COUNT(*) AS n FROM %2$s WHERE import_id = :import AND %1$s IN (:values) GROUP BY %1$s',
                    $field->column(),
                    $field->table(),
                ),
                ['import' => $importId, 'values' => $chunk],
                ['values' => ArrayParameterType::STRING],
            );
            foreach ($rows as $row) {
                $counts[(string) $row['value']] = (int) $row['n'];
            }
        }

        return $counts;
    }

    #[\Override]
    public function replace(LostLineBreakField $field, int $importId, string $from, string $to): int
    {
        return $this->connection->executeStatement(
            \sprintf('UPDATE %2$s SET %1$s = :to WHERE import_id = :import AND %1$s = :from', $field->column(), $field->table()),
            ['to' => $to, 'import' => $importId, 'from' => $from],
        );
    }

    /**
     * @param \Closure(): void $work
     */
    #[\Override]
    public function transactional(\Closure $work): void
    {
        $this->connection->transactional(static function () use ($work): void {
            $work();
        });
    }
}
