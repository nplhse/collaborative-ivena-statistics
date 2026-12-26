<?php

declare(strict_types=1);

namespace App\Import\Infrastructure\Repository;

use App\Import\Application\Contracts\ImportLookupInterface;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use App\User\Domain\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * @extends ServiceEntityRepository<Import>
 */
#[AsAlias(ImportLookupInterface::class)]
final class ImportRepository extends ServiceEntityRepository implements ImportLookupInterface
{
    public function __construct(
        ManagerRegistry $registry,
        private readonly ClockInterface $clock,
    ) {
        parent::__construct($registry, Import::class);
    }

    #[\Override]
    public function findById(int $id): ?Import
    {
        return $this->find($id);
    }

    #[\Override]
    public function findFinishedClosureImports(int $hospitalId): array
    {
        return $this->findBy([
            'hospital' => $hospitalId,
            'type' => ImportType::CLOSURE,
            'status' => [ImportStatus::COMPLETED, ImportStatus::PARTIAL],
        ]);
    }

    /**
     * @return list<array{year: int, month: int, count: int}>
     */
    public function countByMonthLast12Months(): array
    {
        $from = $this->clock->now()->modify('first day of this month')
            ->modify('-11 months')
            ->setTime(0, 0, 0);

        $sql = <<<'SQL'
SELECT EXTRACT(YEAR FROM created_at)::INT AS year,
       EXTRACT(MONTH FROM created_at)::INT AS month,
       COUNT(id)::INT AS count
FROM import
WHERE created_at >= :from
GROUP BY 1, 2
ORDER BY 1 ASC, 2 ASC
SQL;

        /** @var list<array{year:numeric-string|int,month:numeric-string|int,count:numeric-string|int}> $raw */
        $raw = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            $sql,
            ['from' => $from],
            ['from' => Types::DATETIME_IMMUTABLE],
        );

        return $this->mapMonthCountRows($raw);
    }

    /**
     * @param list<array{year:numeric-string|int,month:numeric-string|int,count:numeric-string|int}> $raw
     *
     * @return list<array{year: int, month: int, count: int}>
     */
    private function mapMonthCountRows(array $raw): array
    {
        return array_map(
            static fn (array $row): array => [
                'year' => (int) $row['year'],
                'month' => (int) $row['month'],
                'count' => (int) $row['count'],
            ],
            $raw,
        );
    }

    /**
     * @return array<int, array{year: int, month: int, count: int}>
     */
    public function countImportsByMonthInRange(\DateTimeInterface $from, ?\DateTimeInterface $toExclusive): array
    {
        $qb = $this->createQueryBuilder('i')
            ->where('i.createdAt >= :from')
            ->setParameter('from', $from, Types::DATETIME_IMMUTABLE)
            ->orderBy('i.createdAt', \SortDirection::Ascending);
        if ($toExclusive instanceof \DateTimeInterface) {
            $qb->andWhere('i.createdAt < :toExclusive')
                ->setParameter('toExclusive', $toExclusive, Types::DATETIME_IMMUTABLE);
        }

        /** @var Import[] $rows */
        $rows = $qb->getQuery()->getResult();

        $buckets = [];
        foreach ($rows as $import) {
            $createdAt = $import->getCreatedAt();
            $key = $createdAt->format('Y-m');
            $buckets[$key] ??= 0;
            ++$buckets[$key];
        }

        $result = [];
        foreach ($buckets as $key => $count) {
            [$year, $month] = explode('-', $key);
            $result[] = [
                'year' => (int) $year,
                'month' => (int) $month,
                'count' => $count,
            ];
        }

        usort($result, static fn (array $a, array $b): int => [$a['year'], $a['month']] <=> [$b['year'], $b['month']]);

        return $result;
    }

    /**
     * @param list<int>|null $onlyIds
     *
     * @return list<array{id: int, name: ?string, filePath: ?string, hospitalId: ?int}>
     */
    public function findIdsForRequeue(int $fromId = 1, ?int $onlyId = null, ?array $onlyIds = null, ?int $limit = null): array
    {
        $qb = $this->createQueryBuilder('i')
            ->select('i.id AS id', 'i.name AS name', 'i.filePath AS filePath', 'IDENTITY(i.hospital) AS hospitalId')
            ->orderBy('i.id', \SortDirection::Ascending);

        if (null !== $onlyId) {
            $qb->andWhere('i.id = :onlyId')
                ->setParameter('onlyId', $onlyId);
        } elseif (null !== $onlyIds) {
            if ([] === $onlyIds) {
                return [];
            }

            $qb->andWhere('i.id IN (:onlyIds)')
                ->setParameter('onlyIds', $onlyIds);
        } else {
            $qb->andWhere('i.id >= :fromId')
                ->setParameter('fromId', $fromId);
        }

        if (null !== $limit && $limit > 0) {
            $qb->setMaxResults($limit);
        }

        /** @var list<array{id: int, name: ?string, filePath: ?string, hospitalId: ?int}> $rows */
        $rows = $qb->getQuery()->getArrayResult();

        return $rows;
    }

    /**
     * Stored files with this content of the imports of this type that are older than the given one and whose raw data
     * is still there, oldest first (#2648).
     *
     * @return list<string>
     */
    public function findStoredFilesWithChecksum(ImportType $type, string $checksum, int $olderThanImportId): array
    {
        /** @var list<string> $paths */
        $paths = $this->createQueryBuilder('i')
            ->select('i.filePath')
            ->where('i.type = :type')
            ->andWhere('i.fileChecksum = :checksum')
            ->andWhere('i.rawDataRemovedAt IS NULL')
            ->andWhere('i.filePath IS NOT NULL')
            ->andWhere('i.id < :importId')
            ->setParameter('importId', $olderThanImportId)
            ->setParameter('type', $type->value)
            ->setParameter('checksum', $checksum)
            ->orderBy('i.id', \SortDirection::Ascending)
            ->getQuery()
            ->getSingleColumnResult();

        return $paths;
    }

    /** Lets the import use another stored file. This is storage housekeeping, so it writes no audit entry. */
    public function updateFilePath(Import $import, string $filePath): void
    {
        $this->createQueryBuilder('i')
            ->update()
            ->set('i.filePath', ':filePath')
            ->where('i.id = :id')
            ->setParameter('filePath', $filePath)
            ->setParameter('id', $import->getId())
            ->getQuery()
            ->execute();
        $this->getEntityManager()->refresh($import);
    }

    /**
     * Ids of the imports other than the given ones that use the stored file at this path: those whose raw data is
     * still there (#2648).
     *
     * @param non-empty-list<int> $exceptImportIds
     *
     * @return list<int>
     */
    public function findIdsUsingFile(string $path, array $exceptImportIds): array
    {
        /** @var list<array{id: int}> $rows */
        $rows = $this->createQueryBuilder('i')
            ->select('i.id')
            ->where('i.filePath = :path')
            ->andWhere('i.id NOT IN (:ids)')
            ->andWhere('i.rawDataRemovedAt IS NULL')
            ->setParameter('path', $path)
            ->setParameter('ids', $exceptImportIds)
            ->orderBy('i.id', \SortDirection::Ascending)
            ->getQuery()
            ->getArrayResult();

        return array_column($rows, 'id');
    }

    /**
     * An allocation import of the hospital with the same file content, so the same file is not imported twice (#2647).
     */
    public function findIdWithChecksum(ImportType $type, int $hospitalId, string $checksum): ?int
    {
        /** @var list<array{id: int}> $rows */
        $rows = $this->createQueryBuilder('i')
            ->select('i.id')
            ->where('IDENTITY(i.hospital) = :hospitalId')
            ->andWhere('i.type = :type')
            ->andWhere('i.fileChecksum = :checksum')
            ->setParameter('hospitalId', $hospitalId)
            ->setParameter('type', $type->value)
            ->setParameter('checksum', $checksum)
            ->orderBy('i.id', \SortDirection::Descending)
            ->setMaxResults(1)
            ->getQuery()
            ->getArrayResult();

        return [] === $rows ? null : $rows[0]['id'];
    }

    public function findLatestSuccessfulByHospital(int $hospitalId): ?Import
    {
        /** @var Import|null $import */
        $import = $this->createQueryBuilder('i')
            ->where('IDENTITY(i.hospital) = :hospitalId')
            ->andWhere('i.status IN (:statuses)')
            ->setParameter('hospitalId', $hospitalId)
            ->setParameter('statuses', [ImportStatus::COMPLETED, ImportStatus::PARTIAL])
            ->orderBy('i.createdAt', \SortDirection::Descending)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $import;
    }

    /**
     * @param list<string> $monthKeys list of Y-m keys in chronological order
     *
     * @return array<string, string> Y-m => success|failed|missing
     */
    public function monthlySubmissionStatusForHospital(int $hospitalId, array $monthKeys, \DateTimeInterface $from): array
    {
        $qb = $this->createQueryBuilder('i')
            ->where('IDENTITY(i.hospital) = :hospitalId')
            ->andWhere('i.createdAt >= :from')
            ->setParameter('hospitalId', $hospitalId)
            ->setParameter('from', $from, Types::DATETIME_IMMUTABLE)
            ->orderBy('i.createdAt', \SortDirection::Ascending);

        /** @var Import[] $rows */
        $rows = $qb->getQuery()->getResult();

        $statusByMonth = array_fill_keys($monthKeys, 'missing');
        foreach ($rows as $import) {
            $createdAt = $import->getCreatedAt();
            $key = $createdAt->format('Y-m');
            if (!\array_key_exists($key, $statusByMonth)) {
                continue;
            }
            $isSuccess = \in_array($import->getStatus(), [ImportStatus::COMPLETED, ImportStatus::PARTIAL], true);
            if ($isSuccess) {
                $statusByMonth[$key] = 'success';

                continue;
            }
            if ('missing' === $statusByMonth[$key]) {
                $statusByMonth[$key] = 'failed';
            }
        }

        return $statusByMonth;
    }

    public function hasImportsCreatedByUserSince(User $user, \DateTimeImmutable $since): bool
    {
        $userId = $user->getId();
        if (null === $userId) {
            return false;
        }

        $count = (int) $this->createQueryBuilder('i')
            ->select('COUNT(i.id)')
            ->where('IDENTITY(i.createdBy) = :userId')
            ->andWhere('i.createdAt >= :since')
            ->setParameter('userId', $userId, Types::INTEGER)
            ->setParameter('since', $since, Types::DATETIME_IMMUTABLE)
            ->getQuery()
            ->getSingleScalarResult();

        return $count > 0;
    }

    public function countCreatedSince(\DateTimeInterface $from): int
    {
        return (int) $this->createQueryBuilder('i')
            ->select('COUNT(i.id)')
            ->andWhere('i.createdAt >= :from')
            ->setParameter('from', $from, Types::DATETIME_IMMUTABLE)
            ->getQuery()
            ->getSingleScalarResult();
    }
}
