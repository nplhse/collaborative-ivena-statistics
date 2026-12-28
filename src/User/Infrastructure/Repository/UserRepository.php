<?php

declare(strict_types=1);

namespace App\User\Infrastructure\Repository;

use App\Allocation\Domain\Entity\Hospital;
use App\Shared\Infrastructure\Audit\AuditContext;
use App\User\Domain\Entity\User;
use App\User\Domain\Security\UserRole;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\PasswordUpgraderInterface;

/**
 * @extends ServiceEntityRepository<User>
 */
final class UserRepository extends ServiceEntityRepository implements PasswordUpgraderInterface
{
    public function __construct(
        ManagerRegistry $registry,
        private readonly AuditContext $auditContext,
    ) {
        parent::__construct($registry, User::class);
    }

    /**
     * Usernames are unique regardless of case (#1353, unique index on `LOWER(username)`), so at most one user
     * matches.
     */
    public function findOneByUsernameInsensitive(string $username): ?User
    {
        /** @var User|null $user */
        $user = $this->createQueryBuilder('u')
            ->where('LOWER(u.username) = LOWER(:username)')
            ->setParameter('username', $username)
            ->getQuery()
            ->getOneOrNullResult();

        return $user;
    }

    /**
     * Used to upgrade (rehash) the user's password automatically over time.
     */
    /**
     * Ids of every enabled user, e.g. the recipients of an announcement (#1486).
     *
     * @return list<int>
     */
    public function findEnabledUserIds(): array
    {
        /** @var list<int|string> $ids */
        $ids = $this->createQueryBuilder('u')
            ->select('u.id')
            ->where('u.isEnabled = true')
            ->andWhere('u.deletedAt IS NULL')
            ->orderBy('u.id', \SortDirection::Ascending)
            ->getQuery()
            ->getSingleColumnResult();

        return array_map(static fn (int|string $id): int => (int) $id, $ids);
    }

    /**
     * @param list<string> $requiredRoles
     *
     * @return list<User>
     */
    public function findEnabledVerifiedUsersWithRoles(array $requiredRoles): array
    {
        /** @var list<User> $candidates */
        $candidates = $this->createQueryBuilder('u')
            ->where('u.isEnabled = true')
            ->andWhere('u.deletedAt IS NULL')
            ->andWhere('u.isVerified = true')
            ->andWhere('u.email IS NOT NULL')
            ->andWhere("u.email != ''")
            ->getQuery()
            ->getResult();

        $matched = [];
        foreach ($candidates as $user) {
            $roles = $user->getRoles();
            foreach ($requiredRoles as $requiredRole) {
                if (!\in_array($requiredRole, $roles, true)) {
                    continue 2;
                }
            }

            $matched[] = $user;
        }

        return $matched;
    }

    /**
     * @param list<int> $excludeUserIds
     *
     * @return list<array{id: int, label: string}>
     */
    public function findGrantEligibleUserDatalist(Hospital $hospital, array $excludeUserIds = []): array
    {
        $excludeLookup = array_fill_keys($excludeUserIds, true);
        $ownerId = $hospital->getOwner()?->getId();
        if (null !== $ownerId) {
            $excludeLookup[$ownerId] = true;
        }

        $users = $this->findEnabledVerifiedUsersWithRoles([UserRole::PARTICIPANT]);
        $choices = [];

        foreach ($users as $user) {
            $userId = $user->getId();
            if (null === $userId || isset($excludeLookup[$userId])) {
                continue;
            }

            $username = $user->getUsername();
            if (null === $username || '' === $username) {
                continue;
            }

            $choices[] = [
                'id' => $userId,
                'label' => $username,
            ];
        }

        usort(
            $choices,
            static fn (array $a, array $b): int => strcasecmp($a['label'], $b['label']),
        );

        return $choices;
    }

    /**
     * Accounts that are not removed (ADR 052): the user metric of the start page and the dashboard (#2420).
     */
    public function countNotRemoved(): int
    {
        return (int) $this->createQueryBuilder('u')
            ->select('COUNT(u.id)')
            ->andWhere('u.deletedAt IS NULL')
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Accounts created since the date that are not removed (ADR 052, #2420).
     */
    public function countCreatedSince(\DateTimeInterface $from): int
    {
        return (int) $this->createQueryBuilder('u')
            ->select('COUNT(u.id)')
            ->andWhere('u.deletedAt IS NULL')
            ->andWhere('u.createdAt >= :from')
            ->setParameter('from', $from, Types::DATETIME_IMMUTABLE)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Whether an administrator other than $user can still sign in (#2505): enabled, verified and not removed. Guards
     * that must not leave the platform without an administrator ask this instead of counting the role, because a
     * disabled administrator does not count.
     */
    public function hasOtherActiveAdministrator(User $user): bool
    {
        return array_any(
            $this->findBy(['isEnabled' => true, 'isVerified' => true, 'deletedAt' => null]),
            static fn (User $candidate): bool => $candidate->getId() !== $user->getId()
                && \in_array(UserRole::ADMIN, $candidate->getRoles(), true),
        );
    }

    /**
     * The active administrator with the lowest id: the default author of console commands that write records in the
     * name of the installation (#3485). Active means the same as in {@see self::hasOtherActiveAdministrator()}.
     */
    public function findFirstActiveAdministrator(): ?User
    {
        return array_find(
            $this->findBy(['isEnabled' => true, 'isVerified' => true, 'deletedAt' => null], ['id' => 'ASC']),
            static fn (User $candidate): bool => \in_array(UserRole::ADMIN, $candidate->getRoles(), true),
        );
    }

    /**
     * Usernames that are $prefix itself or $prefix followed by digits, such as demo, demo2, demo3.
     *
     * @return list<string>
     */
    public function findUsernamesMatching(string $prefix): array
    {
        /** @var list<string> $usernames */
        $usernames = $this->getEntityManager()->getConnection()->fetchFirstColumn(
            'SELECT username FROM "user" WHERE username = :name OR username ~ :numbered',
            ['name' => $prefix, 'numbered' => '^'.preg_quote($prefix).'[0-9]+$'],
        );

        return $usernames;
    }

    #[\Override]
    public function upgradePassword(PasswordAuthenticatedUserInterface $user, string $newHashedPassword): void
    {
        if (!$user instanceof User) {
            throw new UnsupportedUserException(sprintf('Instances of "%s" are not supported.', $user::class));
        }

        $user->setPassword($newHashedPassword);
        $this->getEntityManager()->persist($user);
        $this->auditContext->beginIntent('user.security.password_rehashed', []);
        try {
            $this->getEntityManager()->flush();
        } finally {
            $this->auditContext->endIntent();
        }
    }
}
