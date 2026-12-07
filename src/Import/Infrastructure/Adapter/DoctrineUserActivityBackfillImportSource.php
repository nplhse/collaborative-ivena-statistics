<?php

declare(strict_types=1);

namespace App\Import\Infrastructure\Adapter;

use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportStatus;
use App\User\Application\Activity\UserActivityBackfillImportRecord;
use App\User\Application\Contract\UserActivityBackfillImportSourceInterface;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\Uid\Uuid;

/** @psalm-suppress UnusedClass Wired via #[AsAlias] for UserActivityBackfillImportSourceInterface. */
#[AsAlias(UserActivityBackfillImportSourceInterface::class)]
final readonly class DoctrineUserActivityBackfillImportSource implements UserActivityBackfillImportSourceInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    #[\Override]
    public function successfulImports(): array
    {
        // Shapes follow the schema: created_by_id is filtered on NOT NULL, hospital.public_id (Uuid), hospital.name and
        // import.created_at (datetime_immutable) are NOT NULL, and the hospital is an inner join.
        /** @var list<array{
         *     userId: int|string,
         *     hospitalId: int|string,
         *     hospitalPublicId: Uuid,
         *     hospitalName: string,
         *     createdAt: \DateTimeImmutable
         * }> $rows
         */
        $rows = $this->entityManager->createQueryBuilder()
            ->select(
                'IDENTITY(i.createdBy) AS userId',
                'IDENTITY(i.hospital) AS hospitalId',
                'h.publicId AS hospitalPublicId',
                'h.name AS hospitalName',
                'i.createdAt AS createdAt',
            )
            ->from(Import::class, 'i')
            ->innerJoin('i.hospital', 'h')
            ->andWhere('i.status IN (:statuses)')
            ->andWhere('IDENTITY(i.createdBy) IS NOT NULL')
            ->setParameter('statuses', [ImportStatus::COMPLETED, ImportStatus::PARTIAL])
            ->orderBy('i.createdAt', \SortDirection::Ascending)
            ->addOrderBy('i.id', \SortDirection::Ascending)
            ->getQuery()
            ->getArrayResult();

        $records = [];
        foreach ($rows as $row) {
            // An empty name is possible in the column, but gives no useful activity entry.
            $hospitalName = trim($row['hospitalName']);
            if ('' === $hospitalName) {
                continue;
            }

            $records[] = new UserActivityBackfillImportRecord(
                userId: (int) $row['userId'],
                hospitalId: (int) $row['hospitalId'],
                hospitalPublicId: $row['hospitalPublicId']->toRfc4122(),
                hospitalName: $hospitalName,
                createdAt: $row['createdAt'],
            );
        }

        return $records;
    }
}
