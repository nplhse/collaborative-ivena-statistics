<?php

declare(strict_types=1);

namespace App\Tests\Content\Integration\Infrastructure\Reaction;

use App\Content\Application\Reaction\ReactionNotificationTarget;
use App\Content\Infrastructure\Reaction\ActivityReactionTarget;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Entity\User;
use App\User\Domain\Entity\UserActivity;
use App\User\Domain\Enum\UserActivityType;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Which timeline entries signed-in users may react to, and where a reaction notification on one of them leads. That
 * the notification link redirects there is covered by the functional ReactionControllerTest.
 */
final class ActivityReactionTargetTest extends DatabaseKernelTestCase
{
    use ClockSensitiveTrait;

    public function testSignedInUsersSeeActivitiesOfEnabledUsersOnly(): void
    {
        $viewer = UserFactory::createOne();
        $enabled = $this->record(UserFactory::createOne(), UserActivityType::JOINED, '2026-11-01 10:00:00');
        $disabled = $this->record(UserFactory::createOne(['isEnabled' => false]), UserActivityType::JOINED, '2026-11-01 10:00:00');

        $ids = $this->target()->visibleIds([$enabled, $disabled, 999001], $viewer);

        self::assertSame([$enabled], $ids);
    }

    public function testAnnouncementsOfPostsNotYetPublishedAreHidden(): void
    {
        self::mockTime('2026-11-01 10:00:00');
        $viewer = UserFactory::createOne();
        $actor = UserFactory::createOne();
        $due = $this->record($actor, UserActivityType::POST_PUBLISHED, '2026-11-01 10:00:00', ['slug' => 'due']);
        $scheduled = $this->record($actor, UserActivityType::POST_PUBLISHED, '2026-11-01 10:00:01', ['slug' => 'scheduled']);
        $laterJoin = $this->record($actor, UserActivityType::JOINED, '2026-11-01 10:00:01');

        $ids = $this->target()->visibleIds([$due, $scheduled, $laterJoin], $viewer);

        sort($ids);
        self::assertSame([$due, $laterJoin], $ids, 'only post announcements wait for their publication time');
    }

    /**
     * @param array<string, mixed>  $metadata
     * @param array<string, scalar> $parameters
     */
    #[DataProvider('notificationTargets')]
    public function testANotificationLeadsToTheContentOfTheActivity(UserActivityType $type, array $metadata, string $route, array $parameters, ?string $fragment): void
    {
        $owner = UserFactory::createOne();
        $activity = $this->record($owner, $type, '2026-11-01 10:00:00', $metadata);

        $target = $this->target()->notificationTarget($activity);

        self::assertEquals(new ReactionNotificationTarget($owner->getId(), null, $route, $parameters, $fragment), $target);
    }

    /**
     * @return iterable<string, array{UserActivityType, array<string, mixed>, string, array<string, scalar>, ?string}>
     */
    public static function notificationTargets(): iterable
    {
        yield 'post' => [UserActivityType::POST_PUBLISHED, ['slug' => 'a-post'], 'app_blog_show', ['slug' => 'a-post'], null];
        yield 'comment' => [UserActivityType::COMMENT_CREATED, ['postSlug' => 'a-post', 'commentId' => 7], 'app_blog_show', ['slug' => 'a-post'], 'reactions-comment-7'];
        yield 'comment without id' => [UserActivityType::COMMENT_CREATED, ['postSlug' => 'a-post'], 'app_blog_show', ['slug' => 'a-post'], null];
        yield 'hospital' => [UserActivityType::HOSPITAL_ASSOCIATED, ['hospitalPublicId' => '2ff031a9-3e94-5ece-8ecd-43ca1881d81f'], 'app_explore_hospital_show', ['publicId' => '2ff031a9-3e94-5ece-8ecd-43ca1881d81f'], null];
        yield 'empty slug' => [UserActivityType::POST_PUBLISHED, ['slug' => ''], 'app_activity_timeline', [], null];
        yield 'neither' => [UserActivityType::JOINED, [], 'app_activity_timeline', [], null];
    }

    public function testAMissingActivityHasNoNotificationTarget(): void
    {
        self::assertNull($this->target()->notificationTarget(999001));
    }

    private function target(): ActivityReactionTarget
    {
        return self::getContainer()->get(ActivityReactionTarget::class);
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private function record(User $user, UserActivityType $type, string $occurredAt, array $metadata = []): int
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $activity = new UserActivity($user, $type, new \DateTimeImmutable($occurredAt), uniqid('target-', true), $metadata);
        $entityManager->persist($activity);
        $entityManager->flush();

        return (int) $activity->getId();
    }
}
