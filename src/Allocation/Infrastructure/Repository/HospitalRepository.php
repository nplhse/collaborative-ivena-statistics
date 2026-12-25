<?php

declare(strict_types=1);

namespace App\Allocation\Infrastructure\Repository;

use App\Allocation\Application\Contracts\HospitalLookupInterface;
use App\Allocation\Application\Contracts\MyHospitalsReaderInterface;
use App\Allocation\Domain\Entity\DispatchArea;
use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Entity\HospitalAccessGrant;
use App\Allocation\Domain\Entity\State;
use App\Allocation\Domain\Enum\HospitalLocation;
use App\Allocation\Domain\Enum\HospitalPermission;
use App\Allocation\Domain\Enum\HospitalSize;
use App\Allocation\Domain\Enum\HospitalTier;
use App\Allocation\Domain\Enum\SubmissionRhythm;
use App\Allocation\UI\Http\DTO\HospitalQueryParametersDTO;
use App\Shared\Infrastructure\Doctrine\SortDirections;
use App\Shared\Infrastructure\Repository\PublicIdRepositoryTrait;
use App\User\Domain\Entity\User;
use App\User\Domain\Security\UserRole;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Uid\Uuid;

/**
 * @extends ServiceEntityRepository<Hospital>
 */
final class HospitalRepository extends ServiceEntityRepository implements HospitalLookupInterface, MyHospitalsReaderInterface
{
    use PublicIdRepositoryTrait;

    public function __construct(
        ManagerRegistry $registry,
        private readonly HospitalAccessGrantRepository $hospitalAccessGrantRepository,
    ) {
        parent::__construct($registry, Hospital::class);
    }

    #[\Override]
    public function findById(int $id): ?Hospital
    {
        $entity = $this->find($id);

        return $entity instanceof Hospital ? $entity : null;
    }

    /**
     * @param list<int> $ids
     *
     * @return array<int, string>
     */
    #[\Override]
    public function findNamesByIds(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }

        /** @var list<array{id: int|string, name: string}> $rows */
        $rows = $this->createQueryBuilder('h')
            ->select('h.id', 'h.name')
            ->andWhere('h.id IN (:ids)')
            ->setParameter('ids', array_values(array_unique($ids)))
            ->getQuery()
            ->getArrayResult();

        $names = [];
        foreach ($rows as $row) {
            $names[(int) $row['id']] = $row['name'];
        }

        return $names;
    }

    /**
     * The chosen submission rhythm of the given hospitals (ADR 051); hospitals without one are left out.
     *
     * @param list<int> $ids
     *
     * @return array<int, SubmissionRhythm>
     */
    public function findSubmissionRhythmsByIds(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }

        /** @var list<array{id: int|string, submissionRhythm: SubmissionRhythm|string}> $rows */
        $rows = $this->createQueryBuilder('h')
            ->select('h.id', 'h.submissionRhythm')
            ->andWhere('h.id IN (:ids)')
            ->andWhere('h.submissionRhythm IS NOT NULL')
            ->setParameter('ids', array_values(array_unique($ids)))
            ->getQuery()
            ->getArrayResult();

        $rhythms = [];
        foreach ($rows as $row) {
            $rhythm = $row['submissionRhythm'];
            $rhythms[(int) $row['id']] = $rhythm instanceof SubmissionRhythm ? $rhythm : SubmissionRhythm::from($rhythm);
        }

        return $rhythms;
    }

    /**
     * Every catalog name. Used to spot a closure file that names another hospital.
     * Callers must not treat a match as permission to import into that hospital.
     *
     * @return array<int, string>
     */
    public function findIdNameMap(): array
    {
        /** @var list<array{id: int|string, name: string|null}> $rows */
        $rows = $this->createQueryBuilder('h')
            ->select('h.id', 'h.name')
            ->getQuery()
            ->getArrayResult();

        $names = [];
        foreach ($rows as $row) {
            $name = $row['name'];
            if (!\is_string($name) || '' === $name) {
                continue;
            }

            $names[(int) $row['id']] = $name;
        }

        return $names;
    }

    /**
     * Every hospital as a choice of the hospital assignment request form (#975), by name: public id and a label
     * with the city, so hospitals of the same name can be told apart.
     *
     * @return list<array{publicId: string, label: string}>
     */
    public function findAssignmentRequestChoices(): array
    {
        /** @var list<array{publicId: Uuid|string, name: string|null, city: string|null}> $rows */
        $rows = $this->createQueryBuilder('h')
            ->select('h.publicId', 'h.name', 'h.address.city AS city')
            ->orderBy('h.name', \SortDirection::Ascending)
            ->addOrderBy('h.id', \SortDirection::Ascending)
            ->getQuery()
            ->getArrayResult();

        $choices = [];
        foreach ($rows as $row) {
            $name = trim((string) $row['name']);
            if ('' === $name) {
                continue;
            }

            $city = trim((string) $row['city']);
            $choices[] = [
                'publicId' => $row['publicId'] instanceof Uuid ? $row['publicId']->toRfc4122() : (string) $row['publicId'],
                'label' => '' === $city ? $name : sprintf('%s (%s)', $name, $city),
            ];
        }

        return $choices;
    }

    public function countParticipating(): int
    {
        return (int) $this->createQueryBuilder('h')
            ->select('COUNT(h.id)')
            ->andWhere('h.isParticipating = true')
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function countParticipatingSince(\DateTimeInterface $from): int
    {
        return (int) $this->createQueryBuilder('h')
            ->select('COUNT(h.id)')
            ->andWhere('h.isParticipating = true')
            ->andWhere('h.participatingSince >= :from')
            ->setParameter('from', $from, Types::DATETIME_IMMUTABLE)
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function getQueryBuilderForAccessibleHospitals(User $user): QueryBuilder
    {
        return $this->getQueryBuilderForHospitalsWithPermission($user, HospitalPermission::View);
    }

    public function getQueryBuilderForHospitalsWithPermission(User $user, HospitalPermission $permission): QueryBuilder
    {
        $qb = $this->queryBuilderForHospitalsWithPermission($user, $permission);

        // No uploads while the hospital's data is being removed (#1539), not even by administrators. Added last, so
        // the permission conditions keep their place in the query.
        if (HospitalPermission::Import === $permission) {
            $qb->andWhere('h.dataRemovalRequestedAt IS NULL');
        }

        return $qb;
    }

    private function queryBuilderForHospitalsWithPermission(User $user, HospitalPermission $permission): QueryBuilder
    {
        $qb = $this->createQueryBuilder('h')
            ->orderBy('h.name', \SortDirection::Ascending);

        if (\in_array(UserRole::ADMIN, $user->getRoles(), true)) {
            return $qb;
        }

        $grantHospitalIds = $this->hospitalAccessGrantRepository->findHospitalIdsForUserWithPermission($user, $permission);
        $userId = $user->getId();
        if (null === $userId) {
            return $qb->andWhere('1 = 0');
        }

        if ([] === $grantHospitalIds) {
            return $qb
                ->andWhere('IDENTITY(h.owner) = :userId')
                ->setParameter('userId', $userId);
        }

        return $qb
            ->andWhere('IDENTITY(h.owner) = :userId OR h.id IN (:grantHospitalIds)')
            ->setParameter('userId', $userId)
            ->setParameter('grantHospitalIds', $grantHospitalIds);
    }

    /**
     * Zählt Krankenhäuser wie {@see getQueryBuilderForAccessibleHospitals}, aber ohne ORDER BY — für Aggregate mit PostgreSQL.
     */
    public function countAccessibleHospitals(User $user): int
    {
        if (\in_array(UserRole::ADMIN, $user->getRoles(), true)) {
            return (int) $this->createQueryBuilder('h')
                ->select('COUNT(h.id)')
                ->getQuery()
                ->getSingleScalarResult();
        }

        return \count($this->getQueryBuilderForHospitalsWithPermission($user, HospitalPermission::Statistics)
            ->select('h.id')
            ->getQuery()
            ->getSingleColumnResult());
    }

    /**
     * Unlike {@see getQueryBuilderForHospitalsWithPermission()} there is no admin bypass.
     *
     * @return list<array{hospital: Hospital, owned: bool, grantPermissions: int|null}>
     */
    #[\Override]
    public function findOwnedOrGrantedForUser(User $user): array
    {
        $userId = $user->getId();
        if (null === $userId) {
            return [];
        }

        /** @var list<array{0: Hospital, ownerId: int|string|null, grantPermissions: int|string|null}> $rows */
        $rows = $this->createQueryBuilder('h')
            // State and dispatch area are shown on every card; fetch them here instead of one query per hospital.
            ->addSelect('s', 'da', 'IDENTITY(h.owner) AS ownerId', 'g.permissions AS grantPermissions')
            ->leftJoin('h.state', 's')
            ->leftJoin('h.dispatchArea', 'da')
            ->leftJoin(HospitalAccessGrant::class, 'g', Join::ON, 'g.hospital = h AND IDENTITY(g.user) = :userId')
            ->andWhere('IDENTITY(h.owner) = :userId OR g.id IS NOT NULL')
            ->setParameter('userId', $userId, Types::INTEGER)
            ->orderBy('h.name', \SortDirection::Ascending)
            ->addOrderBy('h.id', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        return array_map(
            static fn (array $row): array => [
                'hospital' => $row[0],
                'owned' => null !== $row['ownerId'] && (int) $row['ownerId'] === $userId,
                'grantPermissions' => null === $row['grantPermissions'] ? null : (int) $row['grantPermissions'],
            ],
            $rows,
        );
    }

    public function hospitalListQuery(HospitalQueryParametersDTO $queryParametersDTO): QueryBuilder
    {
        $qb = $this->createQueryBuilder('h')
            ->addSelect('(CASE WHEN h.updatedAt IS NOT NULL THEN h.updatedAt ELSE h.createdAt END) AS HIDDEN sortDate')
            ->addSelect(self::caseOrder('h.location', HospitalLocation::cases()).' AS HIDDEN locationOrder')
            ->addSelect(self::caseOrder('h.tier', HospitalTier::cases()).' AS HIDDEN tierOrder')
            ->addSelect(self::caseOrder('h.size', HospitalSize::cases()).' AS HIDDEN sizeOrder')
            ->leftJoin('h.state', 's')
            ->leftJoin('h.dispatchArea', 'da')
        ;

        $field = self::hospitalListSortField($queryParametersDTO->sortBy);

        if (null !== $queryParametersDTO->tier && '' !== $queryParametersDTO->tier) {
            $qb->andWhere('h.tier = :tier')
                ->setParameter('tier', HospitalTier::from($queryParametersDTO->tier));
        }

        if (null !== $queryParametersDTO->location && '' !== $queryParametersDTO->location) {
            $qb->andWhere('h.location = :location')
                ->setParameter('location', HospitalLocation::from($queryParametersDTO->location));
        }

        if (null !== $queryParametersDTO->size && '' !== $queryParametersDTO->size) {
            $qb->andWhere('h.size = :size')
                ->setParameter('size', HospitalSize::from($queryParametersDTO->size));
        }

        if (null !== $queryParametersDTO->state) {
            $qb->andWhere('s.id = :stateId')
                ->setParameter('stateId', $queryParametersDTO->state);
        }

        if (null !== $queryParametersDTO->dispatchArea) {
            $qb->andWhere('da.id = :dispatchAreaId')
                ->setParameter('dispatchAreaId', $queryParametersDTO->dispatchArea);
        }

        if (null !== $queryParametersDTO->participating && '' !== $queryParametersDTO->participating) {
            $qb->andWhere('h.isParticipating = :participating')
                ->setParameter(
                    'participating',
                    filter_var($queryParametersDTO->participating, FILTER_VALIDATE_BOOLEAN)
                );
        }

        $direction = SortDirections::fromString($queryParametersDTO->orderBy);
        $qb->orderBy($field, $direction);
        if ('size' === $queryParametersDTO->sortBy) {
            // The size column shows the number of beds next to the size.
            $qb->addOrderBy('h.beds', $direction);
        }

        // The id tie-breaker keeps rows with equal sort values on a stable page.
        $qb->addOrderBy('h.id', $direction);

        if (null !== $queryParametersDTO->search) {
            $qb->andWhere($qb->expr()->like('h.name', ':search'))
                ->setParameter('search', '%'.$queryParametersDTO->search.'%')
            ;
        }

        return $qb;
    }

    /**
     * DQL for the position of a property in the order of its enum cases, because its text sorts alphabetically.
     *
     * @param list<\BackedEnum> $cases
     */
    private static function caseOrder(string $field, array $cases): string
    {
        $branches = '';
        foreach ($cases as $position => $case) {
            $branches .= sprintf(" WHEN %s = '%s' THEN %d", $field, $case->value, $position);
        }

        return '(CASE'.$branches.' ELSE NULL END)';
    }

    /**
     * Maps a public sort key of the hospital list (see HospitalListColumns::SORT_KEYS) to its DQL field.
     */
    public static function hospitalListSortField(string $sortBy): string
    {
        return match ($sortBy) {
            'dispatchArea' => 'da.name',
            'state' => 's.name',
            'location' => 'locationOrder',
            'tier' => 'tierOrder',
            'size' => 'sizeOrder',
            'beds' => 'h.beds',
            'postalCode' => 'h.address.postalCode',
            'city' => 'h.address.city',
            'participatingSince' => 'h.participatingSince',
            'lastChange' => 'sortDate',
            default => 'h.name',
        };
    }

    /**
     * @return list<array{id: int, name: string}>
     */
    public function findFilterSummaries(): array
    {
        /** @var list<array{id: int|string, name: string}> $rows */
        $rows = $this->createQueryBuilder('h')
            ->select('h.id AS id', 'h.name AS name')
            ->orderBy('h.name', \SortDirection::Ascending)
            ->getQuery()
            ->getArrayResult();

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id' => (int) $row['id'],
                'name' => $row['name'],
            ];
        }

        return $out;
    }

    /**
     * @return list<array{id: int, name: string}>
     */
    public function findAccessibleHospitalSummaries(User $user): array
    {
        $rows = $this->getQueryBuilderForAccessibleHospitals($user)
            ->select('h.id AS id', 'h.name AS name')
            ->getQuery()
            ->getArrayResult();

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id' => (int) $row['id'],
                'name' => (string) $row['name'],
            ];
        }

        return $out;
    }

    /**
     * @return list<array{id: int, name: string}>
     */
    public function findAccessibleParticipatingHospitalSummaries(User $user, HospitalPermission $permission = HospitalPermission::Statistics): array
    {
        $rows = $this->getQueryBuilderForHospitalsWithPermission($user, $permission)
            ->andWhere('h.isParticipating = true')
            ->select('h.id AS id', 'h.name AS name')
            ->getQuery()
            ->getArrayResult();

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id' => (int) $row['id'],
                'name' => (string) $row['name'],
            ];
        }

        return $out;
    }

    /**
     * Participating hospitals among the given ids, by name. The caller resolves the ids with
     * {@see \App\Allocation\Application\Service\HospitalPermissionAccess}, so this method checks no permission (#2313).
     *
     * @param list<int> $ids
     *
     * @return list<array{id: int, name: string}>
     */
    public function findParticipatingHospitalSummariesByIds(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }

        /** @var list<array{id: int|string, name: string}> $rows */
        $rows = $this->createQueryBuilder('h')
            ->select('h.id AS id', 'h.name AS name')
            ->andWhere('h.id IN (:ids)')
            ->andWhere('h.isParticipating = true')
            ->setParameter('ids', array_values(array_unique($ids)))
            ->orderBy('h.name', \SortDirection::Ascending)
            ->getQuery()
            ->getArrayResult();

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id' => (int) $row['id'],
                'name' => $row['name'],
            ];
        }

        return $out;
    }

    /**
     * @return list<array{id: int, name: string}>
     */
    public function findExportableHospitalSummaries(User $user): array
    {
        $rows = $this->getQueryBuilderForHospitalsWithPermission($user, HospitalPermission::Export)
            ->select('h.id AS id', 'h.name AS name')
            ->orderBy('h.name', \SortDirection::Ascending)
            ->getQuery()
            ->getArrayResult();

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id' => (int) $row['id'],
                'name' => (string) $row['name'],
            ];
        }

        return $out;
    }

    /**
     * @return list<Hospital>
     */
    #[\Override]
    public function findByState(State $state): array
    {
        $stateId = $state->getId();
        if (null === $stateId) {
            return [];
        }

        /** @var list<Hospital> $hospitals */
        $hospitals = $this->createQueryBuilder('h')
            ->addSelect('s')
            ->innerJoin('h.state', 's')
            ->andWhere('h.state = :state')
            ->setParameter('state', $stateId, Types::INTEGER)
            ->orderBy('h.name', \SortDirection::Ascending)
            ->addOrderBy('h.id', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        return $hospitals;
    }

    /**
     * @return list<Hospital>
     */
    #[\Override]
    public function findByDispatchArea(DispatchArea $dispatchArea): array
    {
        $dispatchAreaId = $dispatchArea->getId();
        if (null === $dispatchAreaId) {
            return [];
        }

        /** @var list<Hospital> $hospitals */
        $hospitals = $this->createQueryBuilder('h')
            ->andWhere('h.dispatchArea = :dispatchArea')
            ->setParameter('dispatchArea', $dispatchAreaId, Types::INTEGER)
            ->orderBy('h.name', \SortDirection::Ascending)
            ->addOrderBy('h.id', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        return $hospitals;
    }

    /**
     * @return list<Hospital>
     */
    public function findParticipatingWithOwner(): array
    {
        /** @var list<Hospital> $hospitals */
        $hospitals = $this->createQueryBuilder('h')
            ->addSelect('o')
            ->innerJoin('h.owner', 'o')
            ->andWhere('h.isParticipating = true')
            ->orderBy('h.id', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        return $hospitals;
    }
}
