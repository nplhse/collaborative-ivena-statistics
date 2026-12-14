<?php

declare(strict_types=1);

namespace App\Tests\Notification\Functional\Controller;

use App\Notification\Domain\Entity\Notification;
use App\Notification\Infrastructure\Factory\NotificationFactory;
use App\Notification\Infrastructure\Factory\NotificationRecipientStateFactory;
use App\Tests\Support\Foundry\DatabaseWebTestCase;
use App\Tests\Support\Security\InteractsWithAuthenticatedUser;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Wiring of the inbox actions: forms, CSRF, ownership, redirects and flash messages. What the writer changes
 * (own entries only, counters, unread-only removal) is checked in DbalNotificationInboxWriterTest; the id list
 * of a bulk action, including the limit of 100 ids, in BulkSelectionTest.
 */
final class NotificationActionControllerTest extends DatabaseWebTestCase
{
    use InteractsWithAuthenticatedUser;

    public function testOpenMarksReadAndRedirectsToTheStoredRoute(): void
    {
        $client = self::createClient();
        $user = $this->loginWithState($client, unread: 1);
        $notification = NotificationFactory::createOne(['recipient' => $user, 'actionRoute' => 'app_settings_index']);

        $client->request(Request::METHOD_GET, '/notifications/'.$notification->getId().'/open');

        self::assertResponseRedirects('/settings');
        self::assertNotNull($this->column('read_at', $notification));
    }

    /**
     * Turbo prefetches links on hover; browsers may prefetch too. Opening marks an entry as read, so a
     * prefetch must not open it.
     */
    #[DataProvider('prefetchHeaders')]
    public function testPrefetchingTheOpenLinkLeavesTheEntryUnread(string $header, string $value): void
    {
        $client = self::createClient();
        $user = $this->loginWithState($client, unread: 1);
        $notification = NotificationFactory::createOne(['recipient' => $user, 'actionRoute' => 'app_settings_index']);

        $client->request(Request::METHOD_GET, '/notifications/'.$notification->getId().'/open', server: [$header => $value]);

        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        self::assertNull($this->column('read_at', $notification));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function prefetchHeaders(): iterable
    {
        yield 'Turbo' => ['HTTP_X_SEC_PURPOSE', 'prefetch'];
        yield 'speculation rules' => ['HTTP_SEC_PURPOSE', 'prefetch;prerender'];
        yield 'older browsers' => ['HTTP_PURPOSE', 'prefetch'];
    }

    #[DataProvider('listPages')]
    public function testOpenLinksOptOutOfTurboPrefetching(string $page): void
    {
        $client = self::createClient();
        $user = $this->loginWithState($client, unread: 1);
        NotificationFactory::createOne(['recipient' => $user, 'actionRoute' => 'app_settings_index']);

        $crawler = $client->request(Request::METHOD_GET, $page);

        self::assertSame('false', $crawler->filter('[data-testid="notification-item-link"]')->attr('data-turbo-prefetch'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function listPages(): iterable
    {
        yield 'overview' => ['/notifications'];
        yield 'dropdown' => ['/notifications/dropdown'];
    }

    public function testOpenWithoutUsableTargetFallsBackToTheOverview(): void
    {
        $client = self::createClient();
        $user = $this->loginWithState($client, unread: 1);
        $notification = NotificationFactory::createOne(['recipient' => $user, 'actionRoute' => 'app_route_that_was_removed']);

        $client->request(Request::METHOD_GET, '/notifications/'.$notification->getId().'/open');

        self::assertResponseRedirects('/notifications');
    }

    /**
     * The token comes from a form of an own entry; the tokens are not bound to the entry.
     */
    #[DataProvider('entryActions')]
    public function testEntriesOfOtherUsersAreNotFound(string $method, string $action, ?string $form): void
    {
        $client = self::createClient();
        $user = $this->loginWithState($client, unread: 1);
        $own = NotificationFactory::createOne(['recipient' => $user]);
        $foreign = NotificationFactory::createOne(['recipient' => UserFactory::new(), 'actionRoute' => 'app_settings_index']);
        $token = null === $form ? null : $this->buttonToken($client, '[data-notification-id="'.$own->getId().'"] [data-testid="'.$form.'"]');

        $client->request($method, '/notifications/'.$foreign->getId().'/'.$action, null === $token ? [] : ['_token' => $token]);

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        self::assertSame([null, null], [$this->column('read_at', $foreign), $this->column('removed_at', $foreign)]);
    }

    /**
     * @return iterable<string, array{string, string, ?string}>
     */
    public static function entryActions(): iterable
    {
        yield 'open' => [Request::METHOD_GET, 'open', null];
        yield 'mark read' => [Request::METHOD_POST, 'read', 'notification-item-read'];
        yield 'remove' => [Request::METHOD_POST, 'remove', 'notification-item-remove'];
    }

    public function testMarkReadThroughTheOverviewForm(): void
    {
        $client = self::createClient();
        $user = $this->loginWithState($client, unread: 1);
        $notification = NotificationFactory::createOne(['recipient' => $user]);
        $crawler = $client->request(Request::METHOD_GET, '/notifications');

        $client->submit($crawler->filter('[data-notification-id="'.$notification->getId().'"] [data-testid="notification-item-read"]')->form());

        self::assertResponseRedirects('/notifications');
        self::assertNotNull($this->column('read_at', $notification));
    }

    public function testMarkAllReadReturnsToTheGivenPage(): void
    {
        $client = self::createClient();
        $user = $this->loginWithState($client, unread: 2);
        NotificationFactory::createMany(2, ['recipient' => $user]);
        $crawler = $client->request(Request::METHOD_GET, '/notifications/dropdown?target=/settings');

        $client->submit($crawler->filter('[data-testid="notification-read-all"]')->form());

        self::assertResponseRedirects('/settings');
        self::assertSame(0, $this->unreadCount($user));
    }

    public function testRemoveThroughTheOverviewForm(): void
    {
        $client = self::createClient();
        $user = $this->loginWithState($client, unread: 1);
        $notification = NotificationFactory::createOne(['recipient' => $user]);
        $crawler = $client->request(Request::METHOD_GET, '/notifications');

        $client->submit($crawler->filter('[data-testid="notification-item-remove"]')->form());

        self::assertResponseRedirects('/notifications');
        self::assertNotNull($this->column('removed_at', $notification));
    }

    public function testActionsReturnToTheOverviewForForeignTargets(): void
    {
        $client = self::createClient();
        $user = $this->loginWithState($client, unread: 1);
        NotificationFactory::createOne(['recipient' => $user]);
        $crawler = $client->request(Request::METHOD_GET, '/notifications');

        $client->submit($crawler->filter('[data-testid="notification-read-all"]')->form(['_target' => 'https://example.org/']));

        self::assertResponseRedirects('/notifications');
    }

    #[DataProvider('protectedActions')]
    public function testActionsRejectInvalidCsrfTokens(string $path): void
    {
        $client = self::createClient();
        $user = $this->loginWithState($client, unread: 1);
        $notification = NotificationFactory::createOne(['recipient' => $user]);

        $client->request(Request::METHOD_POST, str_replace('{id}', (string) $notification->getId(), $path), ['_token' => 'invalid', 'bulk_action' => 'read', 'ids' => [(string) $notification->getId()]]);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertSame([null, null], [$this->column('read_at', $notification), $this->column('removed_at', $notification)]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function protectedActions(): iterable
    {
        yield 'mark read' => ['/notifications/{id}/read'];
        yield 'mark all read' => ['/notifications/read-all'];
        yield 'remove' => ['/notifications/{id}/remove'];
        yield 'bulk' => ['/notifications/bulk'];
        yield 'remove all' => ['/notifications/remove-all'];
    }

    public function testTheActionBarStartsWithActionsForAllEntries(): void
    {
        $client = self::createClient();
        $user = $this->loginWithState($client, unread: 2);
        NotificationFactory::createMany(2, ['recipient' => $user]);

        $crawler = $client->request(Request::METHOD_GET, '/notifications');

        self::assertCount(0, $crawler->filter('.page-header [data-testid="notification-read-all"], .page-header [data-testid="notification-remove-all"]'), 'the page header has no actions');
        self::assertCount(1, $crawler->filter('[data-testid="notification-all-actions"]:not(.d-none) [data-testid="notification-read-all"]'));
        self::assertStringContainsString('Remove all', $crawler->filter('[data-testid="notification-remove-all"][data-bs-target="#notification-remove-all-modal"]')->text());
        self::assertCount(1, $crawler->filter('#notification-remove-all-modal form[action="/notifications/remove-all"]'));
        self::assertCount(2, $crawler->filter('[data-testid="notification-item-select"][form="notification-bulk-form"]'));
        self::assertCount(1, $crawler->filter('[data-testid="notification-select-all"]'));
        self::assertCount(1, $crawler->filter('[data-testid="notification-selection-actions"].d-none [data-testid="notification-bulk-read"]'));
        self::assertCount(1, $crawler->filter('[data-testid="notification-bulk-remove"][data-controller="confirm-submit"]'));
        self::assertCount(1, $crawler->filter('[data-testid="notification-bulk-clear"]'));
        $card = $crawler->filter('[data-testid="notification-inbox"]');
        self::assertSame(['bulk-selection', '%count% selected'], [$card->attr('data-controller'), $card->attr('data-bulk-selection-selected-label-value')]);
    }

    public function testAnEmptyInboxHasNoBulkActionsAndNoRemoveAll(): void
    {
        $client = self::createClient();
        $this->loginWithState($client, unread: 0);

        $crawler = $client->request(Request::METHOD_GET, '/notifications');

        self::assertCount(0, $crawler->filter('[data-testid="notification-bulk-actions"], [data-testid="notification-remove-all"]'));
    }

    public function testBulkReadMarksTheSelectedEntriesAndReturnsToThePage(): void
    {
        $client = self::createClient();
        $user = $this->loginWithState($client, unread: 3);
        $entries = NotificationFactory::createMany(3, ['recipient' => $user]);
        $token = $this->formToken($client, '#notification-bulk-form', '/notifications?filter=unread');

        $client->request(Request::METHOD_POST, '/notifications/bulk', [
            '_token' => $token,
            '_target' => '/notifications?filter=unread',
            'bulk_action' => 'read',
            'ids' => [(string) $entries[0]->getId(), (string) $entries[1]->getId()],
        ]);

        self::assertResponseRedirects('/notifications?filter=unread');
        self::assertSame(1, $this->unreadCount($user));
        $client->followRedirect();
        self::assertSelectorTextContains('.alert', '2 notifications were marked as read.');
    }

    public function testBulkRemoveRemovesTheSelectedEntries(): void
    {
        $client = self::createClient();
        $user = $this->loginWithState($client, unread: 2);
        $entries = NotificationFactory::createMany(2, ['recipient' => $user]);
        $token = $this->formToken($client, '#notification-bulk-form');

        $client->request(Request::METHOD_POST, '/notifications/bulk', ['_token' => $token, 'bulk_action' => 'remove', 'ids' => [(string) $entries[0]->getId()]]);

        self::assertResponseRedirects('/notifications');
        self::assertSame([true, null], [null !== $this->column('removed_at', $entries[0]), $this->column('removed_at', $entries[1])]);
        $client->followRedirect();
        self::assertSelectorTextContains('.alert', '1 notification was removed.');
    }

    public function testBulkWithoutSelectionWarnsAndChangesNothing(): void
    {
        $client = self::createClient();
        $user = $this->loginWithState($client, unread: 1);
        NotificationFactory::createOne(['recipient' => $user]);
        $token = $this->formToken($client, '#notification-bulk-form');

        $client->request(Request::METHOD_POST, '/notifications/bulk', ['_token' => $token, 'bulk_action' => 'read']);

        self::assertResponseRedirects('/notifications');
        self::assertSame(1, $this->unreadCount($user));
        $client->followRedirect();
        self::assertSelectorTextContains('.alert', 'No notifications were selected.');
    }

    public function testBulkRejectsAnUnknownAction(): void
    {
        $client = self::createClient();
        $user = $this->loginWithState($client, unread: 1);
        $entry = NotificationFactory::createOne(['recipient' => $user]);
        $token = $this->formToken($client, '#notification-bulk-form');

        $client->request(Request::METHOD_POST, '/notifications/bulk', ['_token' => $token, 'bulk_action' => 'archive', 'ids' => [(string) $entry->getId()]]);

        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        self::assertNull($this->column('read_at', $entry));
    }

    public function testRemoveAllThroughTheModalRemovesEveryEntry(): void
    {
        $client = self::createClient();
        $user = $this->loginWithState($client, unread: 3);
        NotificationFactory::createMany(3, ['recipient' => $user]);
        $crawler = $client->request(Request::METHOD_GET, '/notifications');

        $client->submit($crawler->filter('#notification-remove-all-modal form')->form());

        self::assertResponseRedirects('/notifications');
        $crawler = $client->followRedirect();
        self::assertSelectorTextContains('.alert', '3 notifications were removed.');
        self::assertCount(1, $crawler->filter('[data-testid="notification-inbox-empty"]'));
    }

    public function testTheUnreadFilterOffersToRemoveOnlyUnreadEntries(): void
    {
        $client = self::createClient();
        $user = $this->loginWithState($client, unread: 1);
        NotificationFactory::createOne(['recipient' => $user]);

        $crawler = $client->request(Request::METHOD_GET, '/notifications?filter=unread');

        self::assertStringContainsString('Remove all unread', $crawler->filter('[data-testid="notification-remove-all"]')->text());
        self::assertStringContainsString('Read notifications stay', $crawler->filter('#notification-remove-all-modal')->text());
    }

    public function testRemoveAllWithTheUnreadFilterKeepsReadEntries(): void
    {
        $client = self::createClient();
        $user = $this->loginWithState($client, unread: 2);
        NotificationFactory::createMany(2, ['recipient' => $user]);
        $read = NotificationFactory::createOne(['recipient' => $user]);
        $this->connection()->executeStatement("UPDATE notification SET read_at = '2026-10-22 10:00:00' WHERE id = ?", [$read->getId()]);
        $crawler = $client->request(Request::METHOD_GET, '/notifications?filter=unread');

        $client->submit($crawler->filter('#notification-remove-all-modal form')->form());

        self::assertResponseRedirects('/notifications?filter=unread');
        self::assertNull($this->column('removed_at', $read));
        $client->followRedirect();
        self::assertSelectorTextContains('.alert', '2 notifications were removed.');
    }

    private function formToken(KernelBrowser $client, string $selector, string $page = '/notifications'): string
    {
        $crawler = $client->request(Request::METHOD_GET, $page);

        return (string) $crawler->filter($selector)->filter('input[name="_token"]')->attr('value');
    }

    private function buttonToken(KernelBrowser $client, string $button): string
    {
        $crawler = $client->request(Request::METHOD_GET, '/notifications');

        return (string) $crawler->filter($button)->form()->get('_token')->getValue();
    }

    private function loginWithState(KernelBrowser $client, int $unread): User
    {
        $user = $this->loginAsRoleUser($client);
        NotificationRecipientStateFactory::createOne(['user' => $user, 'unreadCount' => $unread]);

        return $user;
    }

    private function column(string $column, Notification $notification): mixed
    {
        return $this->connection()->fetchOne(\sprintf('SELECT %s FROM notification WHERE id = ?', $column), [$notification->getId()]);
    }

    private function unreadCount(User $user): int
    {
        return (int) $this->connection()->fetchOne('SELECT unread_count FROM notification_recipient_state WHERE user_id = ?', [$user->getId()]);
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
