<?php

declare(strict_types=1);

namespace App\Tests\Content\Integration\Application\Reaction;

use App\Content\Application\Event\ReactionChanged;
use App\Content\Application\Reaction\ReactionService;
use App\Content\Application\Reaction\ReactionTarget;
use App\Content\Application\Reaction\ReactionTargetUnavailableException;
use App\Content\Domain\Entity\Reaction;
use App\Content\Domain\Enum\PostStatus;
use App\Content\Domain\Enum\ReactionTargetType;
use App\Content\Domain\Enum\ReactionType;
use App\Content\Infrastructure\Factory\PostCommentFactory;
use App\Content\Infrastructure\Factory\PostFactory;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Entity\User;
use App\User\Domain\Entity\UserActivity;
use App\User\Domain\Enum\UserActivityType;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

final class ReactionServiceTest extends DatabaseKernelTestCase
{
    use ClockSensitiveTrait;

    /** @var list<ReactionChanged> */
    private array $events = [];

    #[\Override]
    protected function setUp(): void
    {
        self::mockTime('2026-11-21 12:00:00');
        self::bootKernel();
        self::getContainer()->get(EventDispatcherInterface::class)->addListener(ReactionChanged::class, function (ReactionChanged $event): void {
            $this->events[] = $event;
        });
    }

    public function testSetsTheReaction(): void
    {
        $user = UserFactory::createOne();
        $post = PostFactory::createOne();
        $target = new ReactionTarget(ReactionTargetType::Post, (int) $post->getId());

        $this->service()->toggle($user, $target, ReactionType::Like);

        self::assertSame([ReactionType::Like], $this->storedTypes());
        self::assertSame([[null, ReactionType::Like]], $this->changes());
        self::assertSame($post->getId(), $this->events[0]->targetId);
        self::assertSame($user->getId(), $this->events[0]->userId);
    }

    public function testAnotherReactionReplacesTheFirstOne(): void
    {
        $user = UserFactory::createOne();
        $target = new ReactionTarget(ReactionTargetType::Post, (int) PostFactory::createOne()->getId());
        $this->service()->toggle($user, $target, ReactionType::Like);

        $this->service()->toggle($user, $target, ReactionType::Rocket);

        self::assertSame([ReactionType::Rocket], $this->storedTypes());
        self::assertSame([[null, ReactionType::Like], [ReactionType::Like, ReactionType::Rocket]], $this->changes());
    }

    public function testTheSameReactionAgainRemovesIt(): void
    {
        $user = UserFactory::createOne();
        $target = new ReactionTarget(ReactionTargetType::Post, (int) PostFactory::createOne()->getId());
        $this->service()->toggle($user, $target, ReactionType::Rocket);

        $this->service()->toggle($user, $target, ReactionType::Rocket);

        self::assertSame([], $this->storedTypes());
        self::assertSame([[null, ReactionType::Rocket], [ReactionType::Rocket, null]], $this->changes());
    }

    public function testUsersReactIndependently(): void
    {
        $post = PostFactory::createOne();
        $target = new ReactionTarget(ReactionTargetType::Post, (int) $post->getId());

        $this->service()->toggle(UserFactory::createOne(), $target, ReactionType::Like);
        $this->service()->toggle(UserFactory::createOne(), $target, ReactionType::Like);

        self::assertSame([ReactionType::Like, ReactionType::Like], $this->storedTypes());
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function postsThatAreNotPublished(): iterable
    {
        yield 'draft' => [['status' => PostStatus::DRAFT]];
        yield 'scheduled' => [['publishedAt' => new \DateTimeImmutable('2026-11-22 08:00:00')]];
    }

    /**
     * @param array<string, mixed> $attributes
     */
    #[DataProvider('postsThatAreNotPublished')]
    public function testRefusesPostsThatAreNotPublished(array $attributes): void
    {
        $user = UserFactory::createOne();
        $post = PostFactory::createOne($attributes);

        $this->expectException(ReactionTargetUnavailableException::class);

        $this->service()->toggle($user, new ReactionTarget(ReactionTargetType::Post, (int) $post->getId()), ReactionType::Like);
    }

    public function testARefusedReactionStoresNothing(): void
    {
        $user = UserFactory::createOne();
        $post = PostFactory::createOne(['status' => PostStatus::DRAFT]);

        try {
            $this->service()->toggle($user, new ReactionTarget(ReactionTargetType::Post, (int) $post->getId()), ReactionType::Like);
            self::fail('A draft must not get reactions.');
        } catch (ReactionTargetUnavailableException) {
        }

        self::assertSame([], $this->storedTypes());
        self::assertSame([], $this->events);
    }

    public function testRefusesCommentsOfUnpublishedPosts(): void
    {
        $user = UserFactory::createOne();
        $comment = PostCommentFactory::createOne(['post' => PostFactory::createOne(['status' => PostStatus::DRAFT])]);

        $this->expectException(ReactionTargetUnavailableException::class);

        $this->service()->toggle($user, new ReactionTarget(ReactionTargetType::Comment, (int) $comment->getId()), ReactionType::Like);
    }

    public function testAcceptsCommentsOfPublishedPosts(): void
    {
        $comment = PostCommentFactory::createOne(['post' => PostFactory::createOne()]);

        $this->service()->toggle(UserFactory::createOne(), new ReactionTarget(ReactionTargetType::Comment, (int) $comment->getId()), ReactionType::Funny);

        self::assertSame([ReactionType::Funny], $this->storedTypes());
    }

    public function testAcceptsActivitiesOfEnabledUsers(): void
    {
        $activity = $this->activity(UserFactory::createOne());

        $this->service()->toggle(UserFactory::createOne(), new ReactionTarget(ReactionTargetType::Activity, $activity), ReactionType::Hooray);

        self::assertSame([ReactionType::Hooray], $this->storedTypes());
    }

    public function testRefusesActivitiesOfDisabledUsers(): void
    {
        $activity = $this->activity(UserFactory::createOne(['isEnabled' => false]));
        $user = UserFactory::createOne();

        $this->expectException(ReactionTargetUnavailableException::class);

        $this->service()->toggle($user, new ReactionTarget(ReactionTargetType::Activity, $activity), ReactionType::Hooray);
    }

    public function testRefusesUnknownIds(): void
    {
        $this->expectException(ReactionTargetUnavailableException::class);

        $this->service()->toggle(UserFactory::createOne(), new ReactionTarget(ReactionTargetType::Post, 999999), ReactionType::Like);
    }

    private function activity(User $user): int
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $activity = new UserActivity($user, UserActivityType::JOINED, new \DateTimeImmutable('2026-11-01 10:00:00'), 'joined-'.$user->getId());
        $entityManager->persist($activity);
        $entityManager->flush();

        return (int) $activity->getId();
    }

    private function service(): ReactionService
    {
        return self::getContainer()->get(ReactionService::class);
    }

    /**
     * @return list<array{?ReactionType, ?ReactionType}>
     */
    private function changes(): array
    {
        return array_map(static fn (ReactionChanged $event): array => [$event->previous, $event->current], $this->events);
    }

    /**
     * @return list<ReactionType>
     */
    private function storedTypes(): array
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();

        return array_map(static fn (Reaction $reaction): ReactionType => $reaction->getType(), $entityManager->getRepository(Reaction::class)->findBy([], ['id' => 'ASC']));
    }
}
