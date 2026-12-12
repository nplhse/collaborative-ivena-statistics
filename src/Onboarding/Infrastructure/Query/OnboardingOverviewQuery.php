<?php

declare(strict_types=1);

namespace App\Onboarding\Infrastructure\Query;

use App\User\Domain\Entity\User;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Reads for the onboarding overview of the administrators (#2476): the accounts that are not removed, the stored
 * onboarding completions and, per release of the "What's new for you" card, who hid it and who opened which item.
 * Which step counts as done and which item applies is decided by the onboarding rules, not here.
 */
final readonly class OnboardingOverviewQuery
{
    /** @psalm-suppress PossiblyUnusedMethod Wired by the container. */
    public function __construct(
        private Connection $connection,
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Accounts that are not removed (ADR 052), oldest first.
     *
     * @return list<User>
     */
    public function accounts(): array
    {
        /** @var list<User> $users */
        $users = $this->entityManager->createQueryBuilder()
            ->select('u')
            ->from(User::class, 'u')
            ->andWhere('u.deletedAt IS NULL')
            ->orderBy('u.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $users;
    }

    /**
     * Stored step completions as user id => step key => completion time.
     *
     * @return array<int, array<string, \DateTimeImmutable>>
     */
    public function storedCompletions(): array
    {
        /** @var list<array{user_id: int|string, step_key: string, completed_at: string}> $rows */
        $rows = $this->connection->fetchAllAssociative('SELECT user_id, step_key, completed_at FROM user_onboarding_step');

        $completions = [];
        foreach ($rows as $row) {
            $completions[(int) $row['user_id']][$row['step_key']] = new \DateTimeImmutable($row['completed_at']);
        }

        return $completions;
    }

    /**
     * Users who hid the card of the release.
     *
     * @return list<int>
     */
    public function dismissedUserIds(string $releaseKey): array
    {
        /** @var list<int|string> $ids */
        $ids = $this->connection->fetchFirstColumn(
            'SELECT user_id FROM user_whats_new_dismissal WHERE release_key = :release',
            ['release' => $releaseKey],
        );

        return array_map(intval(...), $ids);
    }

    /**
     * Users who opened an item of the release's card, as item key => user ids.
     *
     * @return array<string, list<int>>
     */
    public function openedUserIdsByItem(string $releaseKey): array
    {
        /** @var list<array{item_key: string, user_id: int|string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            'SELECT item_key, user_id FROM user_whats_new_item_click WHERE release_key = :release',
            ['release' => $releaseKey],
        );

        $opened = [];
        foreach ($rows as $row) {
            $opened[$row['item_key']][] = (int) $row['user_id'];
        }

        return $opened;
    }
}
