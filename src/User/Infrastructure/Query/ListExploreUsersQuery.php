<?php

declare(strict_types=1);

namespace App\User\Infrastructure\Query;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Entity\HospitalAccessGrant;
use App\User\Application\Explore\UserQueryParameters;
use App\User\Domain\Entity\User;
use App\User\Domain\Security\UserRole;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;

final readonly class ListExploreUsersQuery
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private UserIdsWithEffectiveRoleQuery $userIdsWithEffectiveRole,
    ) {
    }

    public function __invoke(UserQueryParameters $query): QueryBuilder
    {
        $qb = $this->entityManager->createQueryBuilder()
            ->select('u')
            ->from(User::class, 'u')
            ->andWhere('u.isEnabled = true')
            // Removed accounts (ADR 052) are disabled anyway; the explicit condition keeps them out if that changes.
            ->andWhere('u.deletedAt IS NULL');

        $search = null !== $query->search ? trim($query->search) : null;
        if (null !== $search && '' !== $search) {
            $searchTerm = '%'.mb_strtolower($search).'%';
            $qb->andWhere(
                $qb->expr()->orX(
                    $qb->expr()->like('LOWER(u.username)', ':search'),
                    $qb->expr()->like("LOWER(COALESCE(u.displayName, ''))", ':search'),
                    'EXISTS (
                        SELECT 1 FROM '.Hospital::class.' hSearch
                        WHERE hSearch.owner = u AND LOWER(hSearch.name) LIKE :search
                    )',
                    'EXISTS (
                        SELECT 1 FROM '.HospitalAccessGrant::class.' gSearch
                        JOIN gSearch.hospital hGrantSearch
                        WHERE gSearch.user = u AND LOWER(hGrantSearch.name) LIKE :search
                    )',
                ),
            )->setParameter('search', $searchTerm);
        }

        if (null !== $query->hospitalId && $query->hospitalId > 0) {
            $qb->andWhere(
                'EXISTS (
                    SELECT 1 FROM '.Hospital::class.' hFilter
                    WHERE hFilter.owner = u AND hFilter.id = :hospitalId
                )
                OR EXISTS (
                    SELECT 1 FROM '.HospitalAccessGrant::class.' gFilter
                    WHERE gFilter.user = u AND IDENTITY(gFilter.hospital) = :hospitalId
                )',
            )->setParameter('hospitalId', $query->hospitalId);
        }

        // Exact effective roles (role hierarchy), like the role badges (#1812, #1821).
        if ($query->wantsParticipant()) {
            $this->restrictToUserIds($qb, ($this->userIdsWithEffectiveRole)(UserRole::PARTICIPANT), 'participantFilteredUserIds');
        }

        if ($query->wantsBoardMember()) {
            $this->restrictToUserIds($qb, ($this->userIdsWithEffectiveRole)(UserRole::BOARD_MEMBER), 'boardMemberFilteredUserIds');
        }

        $direction = 'desc' === mb_strtolower($query->orderBy) ? \SortDirection::Descending : \SortDirection::Ascending;

        if ('createdAt' === $query->sortBy) {
            $qb->orderBy('u.createdAt', $direction)
                ->addOrderBy('u.id', \SortDirection::Ascending);
        } else {
            // Case-insensitive alphabetical default (username ASC), stable by id.
            $qb->addSelect('LOWER(u.username) AS HIDDEN usernameSort')
                ->orderBy('usernameSort', $direction)
                ->addOrderBy('u.username', $direction)
                ->addOrderBy('u.id', \SortDirection::Ascending);
        }

        return $qb;
    }

    /**
     * @param list<int> $userIds
     */
    private function restrictToUserIds(QueryBuilder $qb, array $userIds, string $parameterName): void
    {
        if ([] === $userIds) {
            $qb->andWhere('1 = 0');

            return;
        }

        $qb->andWhere(sprintf('u.id IN (:%s)', $parameterName))
            ->setParameter($parameterName, $userIds);
    }
}
