<?php

declare(strict_types=1);

namespace App\Allocation\Infrastructure\Query;

use App\Allocation\Application\DTO\SampleAllocation;
use Doctrine\DBAL\Query\QueryBuilder;

/**
 * Reads the newest allocations of a query as samples. The query selects the allocations as `a`.
 */
final class SampleAllocationRows
{
    /**
     * @return list<SampleAllocation>
     */
    public static function newest(QueryBuilder $allocations, int $limit): array
    {
        $rows = $allocations
            ->select(
                'a.public_id',
                'a.created_at',
                'sample_h.name AS hospital_name',
                'COALESCE(sample_n.code, sample_r.code) AS indication_code',
                'COALESCE(sample_n.name, sample_r.name) AS indication_name',
                'COALESCE(sample_sn.code, sample_sr.code) AS secondary_indication_code',
                'COALESCE(sample_sn.name, sample_sr.name) AS secondary_indication_name',
                'sample_d.name AS department_name',
                'a.gender',
                'a.age',
                'a.urgency',
            )
            ->leftJoin('a', 'hospital', 'sample_h', 'sample_h.id = a.hospital_id')
            ->leftJoin('a', 'department', 'sample_d', 'sample_d.id = a.department_id')
            ->leftJoin('a', 'indication_raw', 'sample_r', 'sample_r.id = a.indication_raw_id')
            ->leftJoin('a', 'indication_normalized', 'sample_n', 'sample_n.id = a.indication_normalized_id')
            ->leftJoin('a', 'indication_raw', 'sample_sr', 'sample_sr.id = a.secondary_indication_raw_id')
            ->leftJoin('a', 'indication_normalized', 'sample_sn', 'sample_sn.id = a.secondary_indication_normalized_id')
            ->orderBy('a.created_at', 'DESC')
            ->addOrderBy('a.id', 'DESC')
            ->setMaxResults($limit)
            ->executeQuery()
            ->fetchAllAssociative();

        return array_map(static fn (array $row): SampleAllocation => new SampleAllocation(
            publicId: (string) $row['public_id'],
            createdAt: new \DateTimeImmutable((string) $row['created_at']),
            hospitalName: self::string($row['hospital_name']),
            indicationCode: self::int($row['indication_code']),
            indicationName: self::string($row['indication_name']),
            secondaryIndicationCode: self::int($row['secondary_indication_code']),
            secondaryIndicationName: self::string($row['secondary_indication_name']),
            departmentName: self::string($row['department_name']),
            gender: self::string($row['gender']),
            age: self::int($row['age']),
            urgency: self::int($row['urgency']),
        ), $rows);
    }

    private static function string(mixed $value): ?string
    {
        return null === $value ? null : (string) $value;
    }

    private static function int(mixed $value): ?int
    {
        return null === $value ? null : (int) $value;
    }
}
