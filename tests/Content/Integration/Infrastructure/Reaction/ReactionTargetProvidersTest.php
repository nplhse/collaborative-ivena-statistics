<?php

declare(strict_types=1);

namespace App\Tests\Content\Integration\Infrastructure\Reaction;

use App\Content\Application\Contract\ReactionTargetProviderInterface;
use App\Content\Application\Reaction\ReactionTargetRegistry;
use App\Content\Domain\Enum\PostStatus;
use App\Content\Domain\Enum\ReactionTargetType;
use App\Content\Infrastructure\Factory\PostCommentFactory;
use App\Content\Infrastructure\Factory\PostFactory;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Entity\UserActivity;
use App\User\Domain\Enum\UserActivityType;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;

final class ReactionTargetProvidersTest extends DatabaseKernelTestCase
{
    /**
     * @return iterable<string, array{ReactionTargetType}>
     */
    public static function targetTypes(): iterable
    {
        foreach (ReactionTargetType::cases() as $type) {
            yield $type->value => [$type];
        }
    }

    #[DataProvider('targetTypes')]
    public function testTheTargetTypeHasAProvider(ReactionTargetType $type): void
    {
        $registry = self::getContainer()->get(ReactionTargetRegistry::class);

        $provider = $registry->get($type);

        self::assertSame($type, $provider?->targetType());
    }

    public function testTheRegistryHoldsOneProviderPerTargetType(): void
    {
        $registry = self::getContainer()->get(ReactionTargetRegistry::class);

        $providers = $registry->all();

        self::assertCount(\count(ReactionTargetType::cases()), $providers);
    }

    #[DataProvider('targetTypes')]
    public function testNoIdsAreVisibleWithoutInput(ReactionTargetType $type): void
    {
        $viewer = UserFactory::createOne();
        $provider = $this->provider($type);

        $ids = $provider->visibleIds([], $viewer);

        self::assertSame([], $ids);
    }

    #[DataProvider('targetTypes')]
    public function testNoIdsExistWithoutInput(ReactionTargetType $type): void
    {
        $provider = $this->provider($type);

        $ids = $provider->existingIds([]);

        self::assertSame([], $ids);
    }

    public function testExistingPostIdsIgnoreVisibility(): void
    {
        $draft = PostFactory::createOne(['status' => PostStatus::DRAFT]);
        $provider = $this->provider(ReactionTargetType::Post);

        $ids = $provider->existingIds([(int) $draft->getId(), 999001]);

        self::assertSame([(int) $draft->getId()], $ids);
    }

    public function testExistingCommentIdsIgnoreVisibility(): void
    {
        $comment = PostCommentFactory::createOne(['post' => PostFactory::createOne(['status' => PostStatus::DRAFT])]);
        $provider = $this->provider(ReactionTargetType::Comment);

        $ids = $provider->existingIds([(int) $comment->getId(), 999002]);

        self::assertSame([(int) $comment->getId()], $ids);
    }

    public function testExistingActivityIdsIgnoreVisibility(): void
    {
        $activity = $this->activityOfADisabledUser();
        $provider = $this->provider(ReactionTargetType::Activity);

        $ids = $provider->existingIds([$activity, 999003]);

        self::assertSame([$activity], $ids);
    }

    public function testVisitorsSeeNoActivities(): void
    {
        $activity = $this->activityOfADisabledUser();
        $provider = $this->provider(ReactionTargetType::Activity);

        $ids = $provider->visibleIds([$activity], null);

        self::assertSame([], $ids);
    }

    private function provider(ReactionTargetType $type): ReactionTargetProviderInterface
    {
        $provider = self::getContainer()->get(ReactionTargetRegistry::class)->get($type);
        self::assertNotNull($provider);

        return $provider;
    }

    private function activityOfADisabledUser(): int
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $activity = new UserActivity(UserFactory::createOne(['isEnabled' => false]), UserActivityType::JOINED, new \DateTimeImmutable('2026-11-01'), 'joined-provider-test');
        $entityManager->persist($activity);
        $entityManager->flush();

        return (int) $activity->getId();
    }
}
