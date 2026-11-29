<?php

declare(strict_types=1);

namespace App\Tests\Shared\Functional\Layout;

use App\Notification\Infrastructure\Factory\NotificationRecipientStateFactory;
use App\Tests\Support\Foundry\DatabaseWebTestCase;
use App\Tests\Support\Security\InteractsWithAuthenticatedUser;
use App\User\Domain\Factory\UserFactory;
use App\User\Domain\Security\UserRole;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;

/**
 * The user menu in the navbar: entries per role, the own avatar and the unread badge.
 *
 * The avatar itself (initials, colours, fallback): User/Unit/UI/Twig/UserAvatarTest and
 * User/Integration/Twig/UserAvatarComponentTest.
 */
final class UserMenuTest extends DatabaseWebTestCase
{
    use InteractsWithAuthenticatedUser;

    /**
     * @return iterable<string, array{list<string>, list<string>}>
     */
    public static function menuEntriesByRole(): iterable
    {
        yield 'user: own profile, no hospitals' => [
            [UserRole::USER],
            ['user-menu-profile', 'user-menu-notifications', 'user-menu-settings', 'user-menu-logout'],
        ];
        yield 'participant: profile and hospitals' => [
            [UserRole::USER, UserRole::PARTICIPANT],
            ['user-menu-profile', 'user-menu-hospitals', 'user-menu-requests', 'user-menu-notifications', 'user-menu-settings', 'user-menu-logout'],
        ];
        yield 'admin: backend in the last section' => [
            [UserRole::USER, UserRole::ADMIN],
            ['user-menu-profile', 'user-menu-hospitals', 'user-menu-requests', 'user-menu-notifications', 'user-menu-settings', 'user-menu-backend', 'user-menu-logout'],
        ];
    }

    /**
     * @param list<string> $roles
     * @param list<string> $expectedEntries
     */
    #[DataProvider('menuEntriesByRole')]
    public function testMenuEntriesFollowTheRoles(array $roles, array $expectedEntries): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne(['roles' => $roles]));

        $crawler = $client->request(Request::METHOD_GET, '/settings');

        self::assertResponseIsSuccessful();
        self::assertSame($expectedEntries, $this->menuEntries($crawler));
    }

    public function testProfileEntryLinksToTheOwnPublicProfile(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne(['username' => 'menu-user', 'roles' => [UserRole::USER]]));

        $crawler = $client->request(Request::METHOD_GET, '/settings');

        self::assertSame('/explore/user/menu-user', $crawler->filter('[data-testid="user-menu-profile"]')->attr('href'));
    }

    public function testNotificationsBadgeIsHiddenWithoutUnreadEntries(): void
    {
        $client = $this->createClientAsRoleUser();

        $crawler = $client->request(Request::METHOD_GET, '/settings');

        self::assertResponseIsSuccessful();
        $badge = $crawler->filter('[data-testid="user-menu-notifications-badge"]');
        self::assertCount(1, $badge, 'the badge is rendered hidden so polling can reveal it');
        self::assertStringContainsString('d-none', (string) $badge->attr('class'));
        self::assertSame('0', $badge->attr('data-unread-count'));
    }

    public function testNotificationsBadgeShowsTheUnreadCount(): void
    {
        $client = self::createClient();
        $user = $this->loginAsRoleUser($client);
        NotificationRecipientStateFactory::createOne(['user' => $user, 'unreadCount' => 3]);

        $crawler = $client->request(Request::METHOD_GET, '/settings');

        self::assertResponseIsSuccessful();
        $badge = $crawler->filter('[data-testid="user-menu-notifications-badge"]');
        self::assertStringNotContainsString('d-none', (string) $badge->attr('class'));
        self::assertSame('3', trim($badge->text()));
        self::assertSame('Notifications, 3 unread', $crawler->filter('[data-testid="user-menu-notifications"]')->attr('aria-label'));
        self::assertSame('3', $crawler->filter('[data-testid="notification-bell-badge"]')->attr('data-unread-count'), 'bell and menu agree');
    }

    public function testNotificationsBadgeCapsLargeCounts(): void
    {
        $client = self::createClient();
        $user = $this->loginAsRoleUser($client);
        NotificationRecipientStateFactory::createOne(['user' => $user, 'unreadCount' => 150]);

        $crawler = $client->request(Request::METHOD_GET, '/settings');

        self::assertResponseIsSuccessful();
        self::assertSame('99+', trim($crawler->filter('[data-testid="user-menu-notifications-badge"]')->text()));
        self::assertSame('150', $crawler->filter('[data-testid="user-menu-notifications-badge"]')->attr('data-unread-count'));
    }

    /**
     * @return list<string>
     */
    private function menuEntries(Crawler $crawler): array
    {
        return array_values(array_map(
            static fn (?string $id): string => (string) $id,
            $crawler->filter('[data-testid="user-menu"] a.dropdown-item[data-testid]')->each(
                static fn (Crawler $node): ?string => $node->attr('data-testid'),
            ),
        ));
    }

    public function testNavbarShowsTheOwnAvatar(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne(['displayName' => 'Michael Müller']));

        $client->request(Request::METHOD_GET, '/settings');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('[data-testid="user-menu-avatar"][data-avatar="initials"]', 'MM');
        self::assertSelectorNotExists('.navbar-username', 'the avatar replaces the visible username');
        self::assertSelectorExists('.visually-hidden #user_name');
        self::assertSelectorNotExists('[data-testid="user-menu-avatar"].avatar-impersonating');
        self::assertSelectorExists('a[aria-label="Open user menu"] [data-controller="tooltip"][title="Michael Müller"]');
        self::assertSelectorNotExists('[data-bs-toggle="dropdown"][data-controller~="tooltip"]', 'a dropdown toggle carries no second Bootstrap component (#1419)');
    }

    public function testNavbarShowsTheFallbackAvatarWithoutADisplayName(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne(['username' => 'no-display-name', 'displayName' => null]));

        $client->request(Request::METHOD_GET, '/settings');

        self::assertSelectorExists('[data-testid="user-menu-avatar"][data-avatar="fallback"]');
    }
}
