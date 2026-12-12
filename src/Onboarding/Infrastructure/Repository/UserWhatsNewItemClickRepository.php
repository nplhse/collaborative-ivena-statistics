<?php

declare(strict_types=1);

namespace App\Onboarding\Infrastructure\Repository;

use App\Onboarding\Domain\Entity\UserWhatsNewItemClick;
use App\Onboarding\Domain\Enum\WhatsNewItemKey;
use App\User\Domain\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<UserWhatsNewItemClick>
 */
final class UserWhatsNewItemClickRepository extends ServiceEntityRepository
{
    /** @psalm-suppress PossiblyUnusedMethod */
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, UserWhatsNewItemClick::class);
    }

    /**
     * Stores the first click only; a second click, also one that arrives at the same time, changes nothing.
     */
    public function recordOnce(User $user, string $releaseKey, WhatsNewItemKey $itemKey, \DateTimeImmutable $clickedAt): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            'INSERT INTO user_whats_new_item_click (user_id, release_key, item_key, clicked_at)
             VALUES (:user, :release, :item, :clickedAt)
             ON CONFLICT (user_id, release_key, item_key) DO NOTHING',
            ['user' => $user->getId(), 'release' => $releaseKey, 'item' => $itemKey->value, 'clickedAt' => $clickedAt],
            ['user' => Types::INTEGER, 'clickedAt' => Types::DATETIME_IMMUTABLE],
        );
    }
}
