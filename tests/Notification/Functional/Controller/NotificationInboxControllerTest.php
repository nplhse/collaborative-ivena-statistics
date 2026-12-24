<?php

declare(strict_types=1);

namespace App\Tests\Notification\Functional\Controller;

use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Notification\Application\Inbox\InboxCursor;
use App\Notification\Domain\Entity\Notification;
use App\Notification\Domain\Enum\NotificationAccessScope;
use App\Notification\Infrastructure\Factory\NotificationFactory;
use App\Notification\Infrastructure\Factory\NotificationRecipientStateFactory;
use App\Tests\Support\Foundry\DatabaseWebTestCase;
use App\Tests\Support\Notification\NotificationTestState;
use App\Tests\Support\Security\InteractsWithAuthenticatedUser;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;

use function Zenstruck\Foundry\Persistence\flush_after;

/**
 * Page wiring of the overview and the dropdown. Ordering, paging, filters and counts are checked in
 * NotificationInboxQueryTest, the cursor in InboxCursorTest, visibility in NotificationViewFactoryTest.
 */
final class NotificationInboxControllerTest extends DatabaseWebTestCase
{
    use InteractsWithAuthenticatedUser;

    public function testAnonymousVisitorsAreSentToLogin(): void
    {
        $client = self::createClient();

        $client->request(Request::METHOD_GET, '/notifications');

        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $client->getResponse()->headers->get('Location'));
    }

    public function testEmptyInbox(): void
    {
        $client = $this->createClientAsRoleUser();

        $crawler = $client->request(Request::METHOD_GET, '/notifications');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-testid="notification-inbox-empty"]'));
        self::assertSame('/settings/notifications', $crawler->filter('[data-testid="notification-inbox-empty"] .empty-action a')->attr('href'));
        self::assertCount(0, $crawler->filter('[data-testid="notification-read-all"]'));
        self::assertCount(1, $crawler->filter('[data-testid="notification-bell"]'));
        self::assertCount(0, $crawler->filter('[data-testid="notification-bell-badge"]'));
        self::assertCount(1, $crawler->filter('[data-testid="user-menu-notifications"]'));
        self::assertSame('/settings/notifications', $crawler->filter('[data-testid="notification-settings-link"]')->attr('href'), 'the settings are one click away');
        self::assertSame('Notification settings', $crawler->filter('[data-testid="notification-settings-link"]')->attr('aria-label'));
        self::assertStringNotContainsString('notification.title', $crawler->filter('.breadcrumb')->text(), 'the breadcrumb label is translated');
    }

    public function testOverviewShowsOwnEntriesNewestFirstWithBadge(): void
    {
        $client = self::createClient();
        $user = $this->loginAsRoleUser($client);
        NotificationRecipientStateFactory::createOne(['user' => $user, 'unreadCount' => 2]);
        $older = $this->entry($user, '2026-10-20 10:00:00');
        $newer = NotificationFactory::createOne(['recipient' => $user, 'createdAt' => new \DateTimeImmutable('2026-10-21 10:00:00'), 'actionRoute' => 'app_notification_index']);
        NotificationFactory::createOne(['createdAt' => new \DateTimeImmutable('2026-10-22 10:00:00')]);

        $crawler = $client->request(Request::METHOD_GET, '/notifications');

        self::assertResponseIsSuccessful();
        self::assertSame([(string) $newer->getId(), (string) $older->getId()], $this->itemIds($crawler));
        self::assertSame('2', $crawler->filter('[data-testid="notification-bell-badge"]')->attr('data-unread-count'));
        self::assertSame('', trim($crawler->filter('[data-testid="notification-bell-badge"]')->text()), 'the badge is a dot, the count is in the label');
        self::assertSame('1', $crawler->filter('[data-testid="notification-bell"]')->attr('data-notification-version'));
        self::assertCount(1, $crawler->filter('[data-notification-id="'.$newer->getId().'"] [data-testid="notification-item-link"]'));
        self::assertCount(0, $crawler->filter('[data-notification-id="'.$older->getId().'"] [data-testid="notification-item-link"]'));
        self::assertCount(2, $crawler->filter('[data-testid="notification-item-read"]'));
        self::assertCount(2, $crawler->filter('[data-testid="notification-item-remove"]'));
        self::assertCount(1, $crawler->filter('[data-testid="notification-read-all"]'));
        self::assertCount(0, $crawler->filter('[data-testid="notification-inbox-pagination"]'));
        self::assertStringContainsString('30 days', $crawler->filter('[data-testid="notification-retention-notice"]')->text());
    }

    public function testAFullPageLinksToOlderEntriesKeepingTheFilter(): void
    {
        $client = self::createClient();
        $user = $this->loginAsRoleUser($client);
        $this->twentySixEntries($user);

        $crawler = $client->request(Request::METHOD_GET, '/notifications?filter=unread');

        self::assertCount(25, $crawler->filter('[data-testid="notification-item"]'));
        self::assertStringContainsString('disabled', (string) $crawler->filter('[data-testid="notification-inbox-newer"]')->closest('li')?->attr('class'));
        self::assertStringStartsWith('/notifications?filter=unread&before=', (string) $crawler->filter('[data-testid="notification-inbox-older"]')->attr('href'));
    }

    public function testAnOlderPageLinksBackAndItsActionsReturnToIt(): void
    {
        $client = self::createClient();
        $user = $this->loginAsRoleUser($client);
        $this->twentySixEntries($user);
        $older = (string) $client->request(Request::METHOD_GET, '/notifications')->filter('[data-testid="notification-inbox-older"]')->attr('href');

        $page = $client->request(Request::METHOD_GET, $older);

        self::assertCount(1, $page->filter('[data-testid="notification-item"]'));
        self::assertStringContainsString('disabled', (string) $page->filter('[data-testid="notification-inbox-older"]')->closest('li')?->attr('class'));
        self::assertStringStartsWith('/notifications?after=', (string) $page->filter('[data-testid="notification-inbox-newer"]')->attr('href'));
        self::assertSame($older, $page->filter('[data-testid="notification-item"] input[name="_target"]')->first()->attr('value'), 'actions return to the same page');
    }

    public function testAPageThatBecameEmptyLinksBackToTheNewestEntries(): void
    {
        $client = self::createClient();
        $user = $this->loginAsRoleUser($client);
        $entry = $this->entry($user, '2026-10-01 10:00:00');
        $cursor = new InboxCursor(new \DateTimeImmutable('2026-10-01 10:00:00'), (int) $entry->getId());

        $crawler = $client->request(Request::METHOD_GET, '/notifications?filter=unread&before='.$cursor->encode());

        self::assertResponseIsSuccessful();
        self::assertSame('/notifications?filter=unread', $crawler->filter('[data-testid="notification-inbox-page-empty"] a')->attr('href'));
        self::assertCount(0, $crawler->filter('[data-testid="notification-inbox-pagination"]'));
    }

    public function testTheUnreadFilterShowsOnlyUnreadEntriesAndKeepsItInItsActions(): void
    {
        $client = self::createClient();
        $user = $this->loginAsRoleUser($client);
        NotificationRecipientStateFactory::createOne(['user' => $user, 'unreadCount' => 1]);
        $unread = $this->entry($user, '2026-10-01 10:00:00');
        $this->markRead($this->entry($user, '2026-10-02 10:00:00'));

        $crawler = $client->request(Request::METHOD_GET, '/notifications?filter=unread');

        $unreadTab = $crawler->filter('[data-testid="notification-filter-unread"]');
        self::assertStringContainsString('active', (string) $unreadTab->attr('class'));
        self::assertSame('page', $unreadTab->attr('aria-current'));
        self::assertStringNotContainsString('active', (string) $crawler->filter('[data-testid="notification-filter-all"]')->attr('class'));
        self::assertSame('1', trim($unreadTab->filter('.badge')->text()));
        self::assertSame([(string) $unread->getId()], $this->itemIds($crawler));
        self::assertSame('/notifications?filter=unread', $crawler->filter('form:has([data-testid="notification-read-all"]) input[name="_target"]')->attr('value'));
        self::assertSame('/notifications?filter=unread', $crawler->filter('[data-testid="notification-item"] input[name="_target"]')->first()->attr('value'));
    }

    public function testWithoutFilterTheAllTabIsActiveAndReadEntriesAreListed(): void
    {
        $client = self::createClient();
        $user = $this->loginAsRoleUser($client);
        $read = $this->entry($user, '2026-10-02 10:00:00');
        $this->markRead($read);

        $crawler = $client->request(Request::METHOD_GET, '/notifications');

        self::assertStringContainsString('active', (string) $crawler->filter('[data-testid="notification-filter-all"]')->attr('class'));
        self::assertSame([(string) $read->getId()], $this->itemIds($crawler));
    }

    public function testTheUnreadFilterWithoutUnreadEntriesShowsItsOwnEmptyState(): void
    {
        $client = self::createClient();
        $user = $this->loginAsRoleUser($client);
        $this->markRead($this->entry($user, '2026-10-02 10:00:00'));

        $crawler = $client->request(Request::METHOD_GET, '/notifications?filter=unread');

        self::assertStringContainsString('All caught up', $crawler->filter('[data-testid="notification-inbox-empty"]')->text());
        self::assertSame('/notifications', $crawler->filter('[data-testid="notification-inbox-empty"] .empty-action a')->attr('href'));
        self::assertCount(0, $crawler->filter('[data-testid="notification-filter-unread"] .badge'));
    }

    #[DataProvider('invalidCursors')]
    public function testAnInvalidCursorStartsFromTheNewestEntries(string $url): void
    {
        $client = self::createClient();
        $user = $this->loginAsRoleUser($client);
        $this->entry($user, '2026-10-02 10:00:00');

        $crawler = $client->request(Request::METHOD_GET, $url);

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-testid="notification-item"]'));
        self::assertSame('/notifications', $crawler->filter('[data-testid="notification-item"] input[name="_target"]')->first()->attr('value'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidCursors(): iterable
    {
        yield 'before' => ['/notifications?before=not-a-cursor'];
        yield 'after' => ['/notifications?after=not-a-cursor'];
    }

    public function testTheDropdownShowsTheFiveNewestUnreadEntriesCompactly(): void
    {
        $client = self::createClient();
        $user = $this->loginAsRoleUser($client);
        NotificationRecipientStateFactory::createOne(['user' => $user, 'unreadCount' => 6]);
        $ids = array_map(fn (string $createdAt): string => (string) $this->entry($user, $createdAt)->getId(), [
            '2026-10-01 01:00:00', '2026-10-01 02:00:00', '2026-10-01 03:00:00', '2026-10-01 04:00:00', '2026-10-01 05:00:00', '2026-10-01 06:00:00',
        ]);
        $this->markRead($this->entry($user, '2026-10-02 10:00:00'));

        $crawler = $client->request(Request::METHOD_GET, '/notifications/dropdown?target=/statistics');

        self::assertResponseIsSuccessful();
        self::assertSame([$ids[5], $ids[4], $ids[3], $ids[2], $ids[1]], $this->itemIds($crawler));
        self::assertSame('Show all 7 notifications', trim($crawler->filter('[data-testid="notification-dropdown-show-all"]')->text()));
        self::assertSame('6', trim($crawler->filter('[data-testid="notification-dropdown-unread-count"]')->text()));
        self::assertSame('/statistics', $crawler->filter('[data-testid="notification-dropdown"] input[name="_target"]')->attr('value'));
        self::assertCount(0, $crawler->filter('[data-testid="notification-item-remove"]'), 'the dropdown is compact');
        self::assertCount(5, $crawler->filter('[data-testid="notification-item-read"]'), 'unread entries offer a hover action');
        self::assertCount(1, $crawler->filter('[data-testid="notification-read-all"][aria-label]'), 'mark all as read is an icon button with a label');
        self::assertCount(5, $crawler->filter('[data-testid="notification-item"] .status-dot.bg-primary'), 'unread entries use the primary color');
        self::assertCount(5, $crawler->filter('[data-testid="notification-item"] time[datetime]'), 'each entry shows a relative timestamp');
    }

    public function testTheDropdownRejectsForeignReturnTargets(): void
    {
        $client = self::createClient();
        $user = $this->loginAsRoleUser($client);
        NotificationRecipientStateFactory::createOne(['user' => $user, 'unreadCount' => 1]);
        $this->entry($user, '2026-10-01 01:00:00');

        $crawler = $client->request(Request::METHOD_GET, '/notifications/dropdown?target=//example.org');

        self::assertSame('/notifications', $crawler->filter('input[name="_target"]')->attr('value'));
    }

    public function testTheDropdownWithoutEntries(): void
    {
        $client = $this->createClientAsRoleUser();

        $crawler = $client->request(Request::METHOD_GET, '/notifications/dropdown');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('No unread notifications', $crawler->filter('[data-testid="notification-dropdown-empty"]')->text());
        self::assertSame('Open notifications', trim($crawler->filter('[data-testid="notification-dropdown-show-all"]')->text()));
        self::assertCount(0, $crawler->filter('[data-testid="notification-dropdown-unread-count"]'));
        self::assertCount(0, $crawler->filter('[data-testid="notification-read-all"]'));
    }

    public function testTheDropdownWithOnlyReadEntriesShowsNoEntriesButTheTotal(): void
    {
        $client = self::createClient();
        $user = $this->loginAsRoleUser($client);
        $this->markRead($this->entry($user, '2026-10-01 01:00:00'));

        $crawler = $client->request(Request::METHOD_GET, '/notifications/dropdown');

        self::assertCount(0, $crawler->filter('[data-testid="notification-item"]'));
        self::assertCount(1, $crawler->filter('[data-testid="notification-dropdown-empty"]'));
        self::assertSame('Show 1 notification', trim($crawler->filter('[data-testid="notification-dropdown-show-all"]')->text()));
    }

    public function testEntriesOfRevokedHospitalsShowNoProtectedTextAndRoleEntriesAreHidden(): void
    {
        $client = self::createClient();
        $user = $this->loginAsRoleUser($client);
        $hospital = HospitalFactory::createOne(['owner' => UserFactory::new(), 'name' => 'Klinikum Geheim']);
        $redacted = NotificationFactory::createOne([
            'recipient' => $user,
            'accessScope' => NotificationAccessScope::Hospital,
            'scopeReferenceId' => $hospital->getId(),
            'parameters' => ['hospitalName' => 'Klinikum Geheim'],
            'titleKey' => '{hospitalName}',
            'actionRoute' => 'app_notification_index',
        ]);
        NotificationFactory::createOne(['recipient' => $user, 'accessScope' => NotificationAccessScope::Role, 'requiredRole' => 'ROLE_ADMIN']);

        $crawler = $client->request(Request::METHOD_GET, '/notifications');

        self::assertSame([(string) $redacted->getId()], $this->itemIds($crawler), 'the role-scoped entry is hidden');
        self::assertStringNotContainsString('Klinikum Geheim', (string) $client->getResponse()->getContent());
        self::assertCount(0, $crawler->filter('[data-testid="notification-item-link"]'));
    }

    private function twentySixEntries(User $user): void
    {
        flush_after(static function () use ($user): void {
            NotificationFactory::createSequence(array_map(
                static fn (int $hour): array => ['recipient' => $user, 'createdAt' => new \DateTimeImmutable('2026-10-01 00:00:00')->modify('+'.$hour.' hours')],
                range(0, 25),
            ));
        });
    }

    private function entry(User $user, string $createdAt): Notification
    {
        return NotificationFactory::createOne(['recipient' => $user, 'createdAt' => new \DateTimeImmutable($createdAt)]);
    }

    private function markRead(Notification $notification): void
    {
        new NotificationTestState(self::getContainer()->get(Connection::class))->markRead($notification, new \DateTimeImmutable('2026-10-03 10:00:00'));
    }

    /**
     * @return list<string>
     */
    private function itemIds(Crawler $crawler): array
    {
        return array_values(array_map(strval(...), $crawler->filter('[data-testid="notification-item"]')->each(
            static fn (Crawler $item): string => (string) $item->attr('data-notification-id'),
        )));
    }
}
