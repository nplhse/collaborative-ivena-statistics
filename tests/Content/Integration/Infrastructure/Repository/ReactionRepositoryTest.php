<?php

declare(strict_types=1);

namespace App\Tests\Content\Integration\Infrastructure\Repository;

use App\Content\Application\Contract\ReactionLookupInterface;
use App\Content\Application\Reaction\ReactionTarget;
use App\Content\Domain\Entity\Reaction;
use App\Content\Domain\Enum\ReactionTargetType;
use App\Content\Domain\Enum\ReactionType;
use App\Content\Infrastructure\Repository\ReactionRepository;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(ReactionRepository::class)]
final class ReactionRepositoryTest extends DatabaseKernelTestCase
{
    public function testFindsTheReactionOfThisUserToThisTarget(): void
    {
        $user = UserFactory::createOne();
        $otherUser = UserFactory::createOne();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $now = new \DateTimeImmutable('2026-12-18 10:00');
        $em->persist(new Reaction($user, ReactionTargetType::Post, 1, ReactionType::Like, $now));
        $em->persist(new Reaction($user, ReactionTargetType::Post, 2, ReactionType::Love, $now));
        $em->persist(new Reaction($otherUser, ReactionTargetType::Post, 1, ReactionType::Love, $now));
        $em->flush();
        $lookup = self::getContainer()->get(ReactionLookupInterface::class);

        $found = $lookup->findByUserAndTarget($user, new ReactionTarget(ReactionTargetType::Post, 1));

        self::assertInstanceOf(Reaction::class, $found);
        self::assertSame(ReactionType::Like, $found->getType());
        self::assertNull($lookup->findByUserAndTarget($user, new ReactionTarget(ReactionTargetType::Post, 3)));
    }
}
