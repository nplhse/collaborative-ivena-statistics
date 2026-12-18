<?php

declare(strict_types=1);

namespace App\Content\Infrastructure\Repository;

use App\Content\Application\Contract\ReactionLookupInterface;
use App\Content\Application\Reaction\ReactionTarget;
use App\Content\Domain\Entity\Reaction;
use App\User\Domain\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * @extends ServiceEntityRepository<Reaction>
 */
#[AsAlias(ReactionLookupInterface::class)]
final class ReactionRepository extends ServiceEntityRepository implements ReactionLookupInterface
{
    /** @psalm-suppress PossiblyUnusedMethod Symfony autowires this service */
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Reaction::class);
    }

    #[\Override]
    public function findByUserAndTarget(User $user, ReactionTarget $target): ?Reaction
    {
        return $this->findOneBy(['user' => $user, 'targetType' => $target->type, 'targetId' => $target->id]);
    }
}
