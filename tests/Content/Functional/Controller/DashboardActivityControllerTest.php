<?php

declare(strict_types=1);

namespace App\Tests\Content\Functional\Controller;

use App\Content\Domain\Enum\PostStatus;
use App\Content\Infrastructure\Factory\PostFactory;
use App\User\Application\Activity\UserActivityDeduplicationKey;
use App\User\Application\Explore\ProjectActivityFilters;
use App\User\Application\Explore\ProjectActivityPage;
use App\User\Application\Explore\ProjectActivityQueryInterface;
use App\User\Domain\Entity\User;
use App\User\Domain\Entity\UserActivity;
use App\User\Domain\Enum\UserActivityType;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * The activity preview on the dashboard. Which activities it contains and how posts are previewed is covered by
 * ProjectActivityQueryTest and DoctrinePublishedPostPreviewMapTest; the sentences by ActivitySentenceTest and the
 * relative time by RelativeTimestampFormatterTest.
 */
#[ResetDatabase]
final class DashboardActivityControllerTest extends WebTestCase
{
    use Factories;

    public function testEmptyStateForAuthenticatedUser(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne(['username' => 'activity-empty-user']);
        $client->loginUser($user);
        $client->request(Request::METHOD_GET, '/dashboard/activity');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="dashboard-activity-empty"]');
        self::assertSelectorTextContains('body', 'No recent activity yet.');
    }

    public function testGuestIsDenied(): void
    {
        $client = self::createClient();
        $client->request(Request::METHOD_GET, '/dashboard/activity');

        self::assertResponseRedirects();
    }

    public function testARoleUserSeesNoProfileOrHospitalLinks(): void
    {
        $client = self::createClient();
        $actor = UserFactory::createOne(['username' => 'activity-actor']);
        $actorId = $actor->getId();
        self::assertNotNull($actorId);
        $this->record($actor, UserActivityType::POST_PUBLISHED, new \DateTimeImmutable('2026-05-01 12:00:00'), UserActivityDeduplicationKey::postPublished($actorId, 1), ['title' => 'Hello Post']);
        $this->record($actor, UserActivityType::HOSPITAL_ASSOCIATED, new \DateTimeImmutable('2026-05-03 12:00:00'), UserActivityDeduplicationKey::hospitalAssociated($actorId, 1, 1), [
            'hospitalName' => 'Plain Clinic',
            'hospitalPublicId' => 'dddddddd-dddd-4ddd-8ddd-dddddddddddd',
        ]);
        $client->loginUser(UserFactory::createOne(['username' => 'activity-viewer']));

        $client->request(Request::METHOD_GET, '/dashboard/activity');

        self::assertResponseIsSuccessful();
        self::assertSelectorCount(2, '[data-testid="dashboard-activity-item"]');
        self::assertSelectorTextContains('body', 'Plain Clinic');
        self::assertSelectorNotExists('[data-testid="dashboard-activity-item"] a[href^="/explore/user/"]', 'the feed does not link to profiles');
        self::assertSelectorNotExists('a[href^="/explore/hospital/"]');
    }

    public function testAnActivityShowsItsTimeAsAnAccessibleRelativeTimestamp(): void
    {
        $client = self::createClient();
        $actor = UserFactory::createOne();
        $actorId = $actor->getId();
        self::assertNotNull($actorId);
        $this->record($actor, UserActivityType::JOINED, new \DateTimeImmutable('2026-05-01 12:00:00'), UserActivityDeduplicationKey::joined($actorId));
        $client->loginUser(UserFactory::createOne());

        $crawler = $client->request(Request::METHOD_GET, '/dashboard/activity');

        self::assertResponseIsSuccessful();
        $time = $crawler->filter('[data-testid="dashboard-activity-item"] time');
        self::assertSame('2026-05-01T12:00:00+02:00', $time->attr('datetime'));
        self::assertNotEmpty($time->attr('title'));
        self::assertSame('0', $time->attr('tabindex'));
        self::assertNotEmpty($time->attr('aria-describedby'));
        self::assertDoesNotMatchRegularExpression('/^\d{2}\.\d{2}\.\d{4}$/', trim($time->text()));
        self::assertSelectorExists('[data-testid="dashboard-activity-item"] .visually-hidden');
    }

    public function testParticipantSeesProfileLinksAndPreviewWithoutPagination(): void
    {
        $client = self::createClient();
        $participant = UserFactory::createOne([
            'username' => 'activity-participant',
            'roles' => ['ROLE_USER', 'ROLE_PARTICIPANT'],
        ]);
        $actor = UserFactory::createOne(['username' => 'activity-pager']);
        $actorId = $actor->getId();
        self::assertNotNull($actorId);

        for ($i = 1; $i <= 6; ++$i) {
            $this->record(
                $actor,
                UserActivityType::POST_PUBLISHED,
                new \DateTimeImmutable(sprintf('2026-06-%02d 12:00:00', $i)),
                UserActivityDeduplicationKey::postPublished($actorId, $i),
                ['title' => 'Paged '.$i, 'slug' => 'paged-'.$i],
            );
        }

        $client->loginUser($participant);
        $crawler = $client->request(Request::METHOD_GET, '/dashboard/activity');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="dashboard-activity-item"] a[href^="/explore/user/"]');
        self::assertCount(5, $crawler->filter('[data-testid="dashboard-activity-item"]'));
        self::assertSelectorNotExists('[data-testid="dashboard-activity-next"]');
        self::assertSelectorNotExists('[data-testid="dashboard-activity-load-more"]');
    }

    public function testPreviewIgnoresCursorQueryParameter(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne(['username' => 'activity-cursor-fallback']);
        $userId = $user->getId();
        self::assertNotNull($userId);
        $this->record(
            $user,
            UserActivityType::JOINED,
            new \DateTimeImmutable('2026-01-01 10:00:00'),
            UserActivityDeduplicationKey::joined($userId),
        );

        $client->loginUser($user);
        $client->request(Request::METHOD_GET, '/dashboard/activity?cursor=not-a-cursor');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="dashboard-activity-item"][data-activity-type="joined"]');
    }

    public function testParticipantSeesHospitalNameAsLink(): void
    {
        $client = self::createClient();
        $participant = UserFactory::createOne([
            'username' => 'activity-hospital-viewer',
            'roles' => ['ROLE_USER', 'ROLE_PARTICIPANT'],
        ]);
        $actor = UserFactory::createOne(['username' => 'activity-hospital-actor']);
        $actorId = $actor->getId();
        self::assertNotNull($actorId);
        $this->record(
            $actor,
            UserActivityType::HOSPITAL_ASSOCIATED,
            new \DateTimeImmutable('2026-07-01 09:00:00'),
            UserActivityDeduplicationKey::hospitalAssociated($actorId, 3, 7),
            [
                'hospitalName' => 'Linked Clinic',
                'hospitalPublicId' => 'cccccccc-cccc-4ccc-8ccc-cccccccccccc',
            ],
        );

        $client->loginUser($participant);
        $client->request(Request::METHOD_GET, '/dashboard/activity');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('a[href="/explore/hospital/cccccccc-cccc-4ccc-8ccc-cccccccccccc"]');
        self::assertSelectorTextContains('body', 'Linked Clinic');
    }

    public function testACommentShowsItsExcerpt(): void
    {
        $client = self::createClient();
        $actor = UserFactory::createOne();
        $actorId = $actor->getId();
        self::assertNotNull($actorId);
        $this->record($actor, UserActivityType::COMMENT_CREATED, new \DateTimeImmutable('2026-08-03 09:00:00'), UserActivityDeduplicationKey::commentCreated($actorId, 11), ['postTitle' => 'Commented Post', 'excerpt' => 'Nice work']);
        $client->loginUser(UserFactory::createOne());

        $client->request(Request::METHOD_GET, '/dashboard/activity');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-testid="dashboard-activity-item"][data-activity-type="comment_created"]', 'Nice work');
    }

    public function testAPostWithoutSlugIsNotLinked(): void
    {
        $client = self::createClient();
        $actor = UserFactory::createOne();
        $actorId = $actor->getId();
        self::assertNotNull($actorId);
        $this->record($actor, UserActivityType::POST_PUBLISHED, new \DateTimeImmutable('2026-08-04 09:00:00'), UserActivityDeduplicationKey::postPublished($actorId, 12), ['title' => 'Draft Headline']);
        $client->loginUser(UserFactory::createOne());

        $client->request(Request::METHOD_GET, '/dashboard/activity');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-testid="dashboard-activity-item"]', 'Draft Headline');
        self::assertSelectorNotExists('a[href^="/blog/"]');
    }

    public function testAPublishedPostShowsItsPreviewAndLink(): void
    {
        $client = self::createClient();
        $actor = UserFactory::createOne();
        $actorId = $actor->getId();
        self::assertNotNull($actorId);
        PostFactory::createOne([
            'createdBy' => $actor,
            'slug' => 'hello-post',
            'content' => '<p>Preview paragraph</p><p>Rest</p>',
            'status' => PostStatus::PUBLISHED,
            'publishedAt' => new \DateTimeImmutable('2026-05-01 12:00:00'),
        ]);
        $this->record($actor, UserActivityType::POST_PUBLISHED, new \DateTimeImmutable('2026-05-01 12:00:00'), UserActivityDeduplicationKey::postPublished($actorId, 101), ['title' => 'Hello Post', 'slug' => 'hello-post']);
        $client->loginUser(UserFactory::createOne());

        $client->request(Request::METHOD_GET, '/dashboard/activity');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('[data-testid="activity-post-preview"]', 'Preview paragraph');
        self::assertSelectorExists('a[href="/blog/hello-post"]');
    }

    public function testFeedFailureRendersErrorInsideTheFrame(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $user = UserFactory::createOne(['username' => 'activity-error-user']);
        $client->loginUser($user);

        self::getContainer()->set(ProjectActivityQueryInterface::class, new class implements ProjectActivityQueryInterface {
            public function getPage(
                ?string $cursor,
                int $limit = ProjectActivityPage::PAGE_SIZE,
                ?ProjectActivityFilters $filters = null,
            ): ProjectActivityPage {
                throw new \RuntimeException('activity query failed');
            }
        });

        $client->request(Request::METHOD_GET, '/dashboard/activity');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="dashboard-activity-error"]');
        self::assertSelectorTextContains('body', 'Activity could not be loaded.');
    }

    /**
     * @param array<string, scalar|null> $metadata
     */
    private function record(
        User $user,
        UserActivityType $type,
        \DateTimeImmutable $occurredAt,
        string $deduplicationKey,
        array $metadata = [],
    ): void {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist(new UserActivity(
            user: $user,
            type: $type,
            occurredAt: $occurredAt,
            deduplicationKey: $deduplicationKey,
            metadata: $metadata,
        ));
        $entityManager->flush();
    }

    public function testActivityShowsActorDisplayNameAndAvatar(): void
    {
        $client = self::createClient();
        $viewer = UserFactory::createOne(['username' => 'activity-name-viewer']);
        $actor = UserFactory::createOne(['username' => 'activity-named-actor', 'displayName' => 'Andreas Meyer']);
        $actorId = $actor->getId();
        self::assertNotNull($actorId);

        $this->record(
            $actor,
            UserActivityType::POST_PUBLISHED,
            new \DateTimeImmutable('2026-05-01 12:00:00'),
            UserActivityDeduplicationKey::postPublished($actorId, 1),
            ['title' => 'Named Post', 'slug' => 'named-post'],
        );

        $client->loginUser($viewer);
        $crawler = $client->request(Request::METHOD_GET, '/dashboard/activity');

        self::assertResponseIsSuccessful();
        $item = $crawler->filter('[data-testid="dashboard-activity-item"]')->first();
        self::assertSame('AM', trim($item->filter('[data-testid="activity-actor"] .avatar')->text()));
        self::assertStringContainsString(
            'bg-'.\App\User\UI\Twig\Components\UserAvatar::PALETTE[$actorId % 8].'-lt',
            (string) $item->filter('[data-testid="activity-actor"] .avatar')->attr('class'),
        );
        self::assertStringEndsWith('Andreas Meyer', trim($item->filter('[data-testid="activity-actor"]')->text()));
        self::assertSame('activity-named-actor', $item->filter('[data-testid="activity-actor"]')->attr('title'));
    }
}
