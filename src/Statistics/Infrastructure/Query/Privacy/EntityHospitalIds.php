<?php

declare(strict_types=1);

namespace App\Statistics\Infrastructure\Query\Privacy;

use Doctrine\ORM\QueryBuilder;

/**
 * The hospitals behind the rows of a ranking over a projection column (#1858), read in a second query for the
 * ranked values only. A DISTINCT aggregate in the ranking query itself would sort every row of the projection.
 */
final class EntityHospitalIds
{
    /**
     * @param QueryBuilder   $baseQb    projection query (alias "p") with the ranking's filters, no select yet
     * @param string         $property  projection property of the ranked value, e.g. "departmentId"
     * @param list<int|null> $entityIds ranked values; null stands for the "unknown" row
     *
     * @return array<string, list<int>> hospital ids by entity id ('' for the unknown row)
     */
    public static function fetch(QueryBuilder $baseQb, string $property, array $entityIds): array
    {
        if ([] === $entityIds) {
            return [];
        }

        if (1 !== preg_match('/^[a-zA-Z][a-zA-Z0-9]*$/', $property)) {
            throw new \InvalidArgumentException(sprintf('Invalid projection property "%s".', $property));
        }

        $ids = array_values(array_filter($entityIds, static fn (?int $id): bool => null !== $id));
        $conditions = [];
        if ([] !== $ids) {
            $conditions[] = sprintf('p.%s IN (:rankedEntityIds)', $property);
            $baseQb->setParameter('rankedEntityIds', $ids);
        }
        if (\in_array(null, $entityIds, true)) {
            $conditions[] = sprintf('p.%s IS NULL', $property);
        }

        $baseQb
            ->select(sprintf('p.%s AS entityId', $property), 'p.hospitalId AS hospitalId')
            ->andWhere(implode(' OR ', $conditions))
            ->groupBy('entityId', 'hospitalId');

        /** @var list<array{entityId: int|string|null, hospitalId: int|string}> $rows */
        $rows = $baseQb->getQuery()->getArrayResult();

        $byEntity = [];
        foreach ($rows as $row) {
            $key = null === $row['entityId'] ? '' : (string) $row['entityId'];
            $byEntity[$key][] = (int) $row['hospitalId'];
        }

        foreach ($byEntity as $key => $hospitalIds) {
            sort($hospitalIds);
            $byEntity[$key] = $hospitalIds;
        }

        return $byEntity;
    }
}
