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
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * The activity page and its feed frame. Which activities a page contains, the filters, paging and scheduled posts are
 * covered by ProjectActivityQueryTest; the previews by DoctrinePublishedPostPreviewMapTest.
 */
#[ResetDatabase]
final class ActivityTimelineControllerTest extends WebTestCase
{
    public function testEmptyStateForAuthenticatedUser(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne(['username' => 'timeline-empty-user']));

        $client->request(Request::METHOD_GET, '/activity');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="activity-timeline-empty"]');
        self::assertSelectorTextContains('body', 'No activity yet.');
        self::assertSelectorExists('[data-testid="footer-nav-activity"]');
        self::assertSelectorNotExists('header a[href="/activity"]');
        self::assertSelectorNotExists('[data-testid="nav-activity"]');
        self::assertSelectorExists('.col-md-3 [data-testid="activity-timeline-filters"]');
        self::assertSelectorExists('.col-md-9 [data-testid="activity-timeline-feed"]');
        self::assertSelectorExists('[data-testid="activity-timeline-type-all"].active');
        self::assertSelectorNotExists('select[name="type"]');
    }

    #[DataProvider('pages')]
    public function testGuestIsDenied(string $uri): void
    {
        $client = self::createClient();

        $client->request(Request::METHOD_GET, $uri);

        self::assertResponseRedirects();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function pages(): iterable
    {
        yield 'page' => ['/activity'];
        yield 'feed' => ['/activity/feed'];
    }

    public function testARoleUserSeesNoProfileOrHospitalLinks(): void
    {
        $client = self::createClient();
        $actor = UserFactory::createOne(['username' => 'timeline-actor']);
        $this->record($actor, UserActivityType::POST_PUBLISHED, '2026-05-01 12:00:00', UserActivityDeduplicationKey::postPublished($this->id($actor), 31), ['title' => 'Hello Post']);
        $this->record($actor, UserActivityType::HOSPITAL_ASSOCIATED, '2026-05-03 12:00:00', UserActivityDeduplicationKey::hospitalAssociated($this->id($actor), 1, 1), [
            'hospitalName' => 'Plain Clinic',
            'hospitalPublicId' => 'dddddddd-dddd-4ddd-8ddd-dddddddddddd',
        ]);
        $client->loginUser(UserFactory::createOne());

        $client->request(Request::METHOD_GET, '/activity');

        self::assertResponseIsSuccessful();
        self::assertSelectorCount(2, '[data-testid="activity-timeline-item"]');
        self::assertSelectorTextContains('[data-testid="activity-timeline-feed"]', 'Plain Clinic');
        self::assertSelectorNotExists('[data-testid="activity-timeline-item"] a[href^="/explore/user/"]');
        self::assertSelectorNotExists('a[href^="/explore/hospital/"]');
    }

    public function testAParticipantSeesProfileLinks(): void
    {
        $client = self::createClient();
        $actor = UserFactory::createOne(['username' => 'timeline-actor']);
        $this->record($actor, UserActivityType::JOINED, '2026-05-01 12:00:00', UserActivityDeduplicationKey::joined($this->id($actor)));
        $client->loginUser(UserFactory::new()->asParticipant()->create());

        $client->request(Request::METHOD_GET, '/activity');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="activity-timeline-item"] a[href^="/explore/user/"]');
    }

    public function testTheNextPageIsALazyFrameThatKeepsTheFilters(): void
    {
        $client = self::createClient();
        $this->elevenPostsAndAJoin('timeline-pager');
        $client->loginUser(UserFactory::createOne());

        $crawler = $client->request(Request::METHOD_GET, '/activity?type=post_published&user=timeline-pager');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="activity-timeline-type-post_published"].active');
        self::assertSelectorCount(10, '[data-testid="activity-timeline-item"]');
        self::assertSelectorExists('turbo-frame[data-testid="activity-timeline-next"][loading="lazy"][src*="type=post_published"][src*="user=timeline-pager"]');
        self::assertSelectorTextContains('[data-testid="activity-timeline-load-more"]', 'Show more activity');
        self::assertNotNull($crawler->filter('[data-testid="activity-timeline-next"]')->attr('id'));
    }

    public function testTheNextPageFrameShowsTheRemainingActivities(): void
    {
        $client = self::createClient();
        $this->elevenPostsAndAJoin('timeline-pager');
        $client->loginUser(UserFactory::createOne());
        $next = $client->request(Request::METHOD_GET, '/activity?type=post_published&user=timeline-pager')->filter('[data-testid="activity-timeline-next"]');

        $client->request(Request::METHOD_GET, (string) $next->attr('src'), server: ['HTTP_TURBO_FRAME' => (string) $next->attr('id')]);

        self::assertResponseIsSuccessful();
        self::assertSelectorCount(1, '[data-testid="activity-timeline-item"][data-activity-type="post_published"]');
        self::assertSelectorNotExists('[data-testid="activity-timeline-next"]');
    }

    public function testTheFiltersOfTheUrlReachTheFeed(): void
    {
        $client = self::createClient();
        $actor = UserFactory::createOne();
        $this->record($actor, UserActivityType::POST_PUBLISHED, '2026-03-10 12:00:00', UserActivityDeduplicationKey::postPublished($this->id($actor), 51), ['title' => 'Spring Report']);
        $this->record($actor, UserActivityType::POST_PUBLISHED, '2026-03-11 12:00:00', UserActivityDeduplicationKey::postPublished($this->id($actor), 52), ['title' => 'Spring Notes']);
        $this->record($actor, UserActivityType::POST_PUBLISHED, '2026-05-10 12:00:00', UserActivityDeduplicationKey::postPublished($this->id($actor), 53), ['title' => 'Spring Later']);
        $client->loginUser(UserFactory::createOne());

        $client->request(Request::METHOD_GET, '/activity?search=Report&from=2026-03-01&until=2026-03-31');

        self::assertResponseIsSuccessful();
        self::assertSelectorCount(1, '[data-testid="activity-timeline-item"]');
        self::assertSelectorTextContains('[data-testid="activity-timeline-item"]', 'Spring Report');
    }

    public function testAFilterWithoutMatchesHasItsOwnEmptyState(): void
    {
        $client = self::createClient();
        $actor = UserFactory::createOne();
        $this->record($actor, UserActivityType::JOINED, '2026-01-01 10:00:00', UserActivityDeduplicationKey::joined($this->id($actor)));
        $client->loginUser(UserFactory::createOne());

        $client->request(Request::METHOD_GET, '/activity?search=nothing-matches');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="activity-timeline-empty"]');
        self::assertSelectorTextContains('body', 'No activities match the selected filters.');
        self::assertSelectorExists('[data-testid="activity-timeline-empty"] .empty-action a[href="/activity"][target="_top"]');
    }

    public function testInvalidCursorFallsBackToFirstPage(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne(['username' => 'timeline-cursor-fallback']);
        $this->record($user, UserActivityType::JOINED, '2026-01-01 10:00:00', UserActivityDeduplicationKey::joined($this->id($user)));
        $client->loginUser($user);

        $client->request(Request::METHOD_GET, '/activity/feed?cursor=not-a-cursor');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="activity-timeline-item"][data-activity-type="joined"]');
    }

    public function testFeedFailureRendersErrorInsideTheFrame(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $client->loginUser(UserFactory::createOne(['username' => 'timeline-error-user']));
        self::getContainer()->set(ProjectActivityQueryInterface::class, new class implements ProjectActivityQueryInterface {
            public function getPage(
                ?string $cursor,
                int $limit = ProjectActivityPage::PAGE_SIZE,
                ?ProjectActivityFilters $filters = null,
            ): ProjectActivityPage {
                throw new \RuntimeException('activity query failed');
            }
        });

        $client->request(Request::METHOD_GET, '/activity/feed');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="activity-timeline-error"]');
        self::assertSelectorTextContains('body', 'Activity could not be loaded.');
    }

    #[DataProvider('pages')]
    public function testAPublishedPostShowsItsPreviewAndLink(string $uri): void
    {
        $client = self::createClient();
        $actor = UserFactory::createOne();
        PostFactory::createOne([
            'createdBy' => $actor,
            'slug' => 'hello-post',
            'content' => '<p>Timeline intro</p><p>Rest</p>',
            'status' => PostStatus::PUBLISHED,
            'publishedAt' => new \DateTimeImmutable('2026-05-01 12:00:00'),
        ]);
        $this->record($actor, UserActivityType::POST_PUBLISHED, '2026-05-01 12:00:00', UserActivityDeduplicationKey::postPublished($this->id($actor), 201), ['title' => 'Hello Post', 'slug' => 'hello-post']);
        $client->loginUser(UserFactory::createOne());

        $client->request(Request::METHOD_GET, $uri);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('[data-testid="activity-post-preview"]', 'Timeline intro');
        self::assertSelectorExists('a[href="/blog/hello-post"]');
    }

    private function elevenPostsAndAJoin(string $username): void
    {
        $actor = UserFactory::createOne(['username' => $username]);
        for ($day = 1; $day <= 11; ++$day) {
            $this->record($actor, UserActivityType::POST_PUBLISHED, sprintf('2026-06-%02d 12:00:00', $day), UserActivityDeduplicationKey::postPublished($this->id($actor), 40 + $day), ['title' => 'Paged '.$day]);
        }
        $this->record($actor, UserActivityType::JOINED, '2026-06-20 12:00:00', UserActivityDeduplicationKey::joined($this->id($actor)));
    }

    private function id(User $user): int
    {
        $id = $user->getId();
        self::assertNotNull($id);

        return $id;
    }

    /**
     * @param array<string, scalar|null> $metadata
     */
    private function record(User $user, UserActivityType $type, string $occurredAt, string $deduplicationKey, array $metadata = []): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist(new UserActivity(
            user: $user,
            type: $type,
            occurredAt: new \DateTimeImmutable($occurredAt),
            deduplicationKey: $deduplicationKey,
            metadata: $metadata,
        ));
        $entityManager->flush();
    }
}
