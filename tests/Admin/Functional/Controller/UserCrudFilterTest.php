<?php

declare(strict_types=1);

namespace App\Tests\Admin\Functional\Controller;

use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use App\User\Domain\Security\UserRole;
use App\User\Infrastructure\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Review of recent registrations and accounts without participant permissions (#966).
 */
#[ResetDatabase]
final class UserCrudFilterTest extends WebTestCase
{
    use Factories;

    /** Registered in October 2026 without participant permissions, newest first. */
    private const string RECENT_NON_PARTICIPANTS_NEWEST_FIRST = '/admin/user?'
        .'filters[createdAt][comparison]=between'
        .'&filters[createdAt][value]=2026-10-01T00:00'
        .'&filters[createdAt][value2]=2026-10-31T23:59'
        .'&filters[participantPermissions]=0'
        .'&sort[createdAt]=DESC';

    public function testIndexShowsSortableCreatedAtColumn(): void
    {
        $client = $this->createAdminClient();
        $this->createUser('older', '2026-03-01 08:00');
        $this->createUser('newer', '2026-09-01 08:00');

        $crawler = $client->request(Request::METHOD_GET, '/admin/user?sort[createdAt]=DESC');

        self::assertResponseIsSuccessful();
        self::assertSame('Created at', trim($crawler->filter('table thead th[data-column="createdAt"]')->text()));
        self::assertCount(1, $crawler->filter('table thead th[data-column="createdAt"] a'), 'Column header is a sort link.');
        self::assertSame(['newer', 'older', 'filter-admin'], $this->usernames($crawler));
        self::assertStringContainsString('01.09.2026 08:00', $crawler->filter('table tbody')->text());
    }

    public function testTheRolesColumnIsNotSortable(): void
    {
        $client = $this->createAdminClient();
        $this->createUser('participant', '2026-10-01 10:00', [UserRole::PARTICIPANT]);

        $crawler = $client->request(Request::METHOD_GET, '/admin/user?sort[roles]=ASC');

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('table thead th[data-column="roles"] a'), 'Column header is no sort link.');
        self::assertSame(['filter-admin', 'participant'], $this->usernames($crawler));
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('usernameSorts')]
    public function testTheUsernameSortIgnoresCase(string $path, array $expected): void
    {
        $client = $this->createAdminClient();
        $this->createUser('Zoe', '2026-10-01 10:00');
        $this->createUser('anna', '2026-10-02 10:00');
        $this->createUser('Bernd', '2026-10-03 10:00');
        $this->createUser('carl', '2026-10-04 10:00');

        $crawler = $client->request(Request::METHOD_GET, $path);

        self::assertResponseIsSuccessful();
        self::assertSame($expected, $this->usernames($crawler));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function usernameSorts(): iterable
    {
        yield 'default: username ascending' => ['/admin/user', ['anna', 'Bernd', 'carl', 'filter-admin', 'Zoe']];
        yield 'username descending' => ['/admin/user?sort[username]=DESC', ['Zoe', 'filter-admin', 'carl', 'Bernd', 'anna']];
    }

    public function testCombinedFiltersListRecentNonParticipantsNewestFirst(): void
    {
        $client = $this->createAdminClient();
        $this->createUser('old-user', '2026-01-15 10:00');
        $this->createUser('recent-user-a', '2026-10-10 10:00');
        $this->createUser('recent-user-b', '2026-10-20 10:00');
        $this->createUser('recent-participant', '2026-10-15 10:00', [UserRole::PARTICIPANT]);
        $this->createUser('recent-admin', '2026-10-12 10:00', [UserRole::ADMIN]);
        $this->createUser('november-user', '2026-11-01 09:00');

        $crawler = $client->request(Request::METHOD_GET, self::RECENT_NON_PARTICIPANTS_NEWEST_FIRST);

        self::assertResponseIsSuccessful();
        self::assertSame(['recent-user-b', 'recent-user-a'], $this->usernames($crawler));
    }

    public function testTheListOffersTheShortcutToPossiblyUnknownUsersWithoutHelpText(): void
    {
        $client = $this->createAdminClient();

        $crawler = $client->request(Request::METHOD_GET, '/admin/user');

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('.content-header-help');
        self::assertSame(['Possibly unknown users'], $crawler->filter('a.action-newestNonParticipants')->each(static fn (Crawler $button): string => trim($button->text())));
    }

    public function testTheShortcutOpensTheNewestNonParticipants(): void
    {
        $client = $this->createAdminClient();
        $this->createUser('older-user', '2026-09-10 10:00');
        $this->createUser('newer-user', '2026-10-20 10:00');
        $this->createUser('participant', '2026-10-25 10:00', [UserRole::PARTICIPANT]);
        $button = $client->request(Request::METHOD_GET, '/admin/user')->filter('a.action-newestNonParticipants');

        $crawler = $client->click($button->link());

        self::assertResponseIsSuccessful();
        self::assertSame(['newer-user', 'older-user'], $this->usernames($crawler));
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('verifiedFilters')]
    public function testTheVerifiedFilterSeparatesAccountsByEmailVerification(string $value, array $expected): void
    {
        $client = $this->createAdminClient();
        $this->createUser('verified-user', '2026-10-10 10:00');
        $unverified = $this->createUser('unverified-user', '2026-10-11 10:00');
        $unverified->setIsVerified(false);
        \Zenstruck\Foundry\Persistence\save($unverified);

        $crawler = $client->request(Request::METHOD_GET, '/admin/user?filters[isVerified]='.$value.'&sort[username]=ASC');

        self::assertResponseIsSuccessful();
        self::assertSame($expected, $this->usernames($crawler));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function verifiedFilters(): iterable
    {
        yield 'not verified' => ['0', ['unverified-user']];
        yield 'verified' => ['1', ['filter-admin', 'verified-user']];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('participantFilters')]
    public function testParticipantFilterCountsRolesInheritedFromAdmin(string $value, array $expected): void
    {
        $client = $this->createAdminClient();
        $this->createUser('plain-user', '2026-10-10 10:00');
        $this->createUser('participant', '2026-10-11 10:00', [UserRole::PARTICIPANT]);
        $this->createUser('other-admin', '2026-10-12 10:00', [UserRole::ADMIN]);
        $this->createUser('board-only', '2026-10-13 10:00', [UserRole::BOARD_MEMBER]);

        $crawler = $client->request(Request::METHOD_GET, '/admin/user?filters[participantPermissions]='.$value.'&sort[username]=ASC');

        self::assertResponseIsSuccessful();
        self::assertSame($expected, $this->usernames($crawler));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function participantFilters(): iterable
    {
        yield 'with participant permissions' => ['1', ['filter-admin', 'other-admin', 'participant']];
        yield 'without participant permissions' => ['0', ['board-only', 'plain-user']];
    }

    public function testTheFirstPageOfTheReviewStartsWithTheNewestRegistrationAndPagesWithFiltersAndSorting(): void
    {
        $client = $this->clientWithTwentyTwoRecentUsers();

        $crawler = $client->request(Request::METHOD_GET, self::RECENT_NON_PARTICIPANTS_NEWEST_FIRST);

        self::assertResponseIsSuccessful();
        self::assertSame('recent-22', $this->usernames($crawler)[0]);
        $this->assertKeepsReviewState((string) $this->secondPageLink($crawler)->attr('href'));
    }

    public function testTheSecondPageOfTheReviewEndsWithTheOldestRegistration(): void
    {
        $client = $this->clientWithTwentyTwoRecentUsers();
        $secondPage = $this->secondPageLink($client->request(Request::METHOD_GET, self::RECENT_NON_PARTICIPANTS_NEWEST_FIRST));

        $crawler = $client->click($secondPage->link());

        self::assertResponseIsSuccessful();
        self::assertSame(['recent-02', 'recent-01'], $this->usernames($crawler));
    }

    public function testTheDetailLinkOfTheReviewKeepsFiltersAndSorting(): void
    {
        $client = $this->createAdminClient();
        $target = $this->createUser('recent-user', '2026-10-10 10:00');

        $crawler = $client->request(Request::METHOD_GET, self::RECENT_NON_PARTICIPANTS_NEWEST_FIRST);

        $this->assertKeepsReviewState($this->detailLink($crawler, $target));
    }

    public function testTheDetailPageOfTheReviewShowsTheRegistrationAndLinksBackWithFiltersAndSorting(): void
    {
        $client = $this->createAdminClient();
        $target = $this->createUser('recent-user', '2026-10-10 10:00');
        $detailLink = $this->detailLink($client->request(Request::METHOD_GET, self::RECENT_NON_PARTICIPANTS_NEWEST_FIRST), $target);

        $crawler = $client->request(Request::METHOD_GET, $detailLink);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('10.10.2026 10:00', $crawler->text());
        $this->assertKeepsReviewState((string) $crawler->filter('a.action-index')->first()->attr('href'));
    }

    public function testTheBackLinkOfTheDetailPageReturnsToTheFilteredList(): void
    {
        $client = $this->createAdminClient();
        $target = $this->createUser('recent-user', '2026-10-10 10:00');
        $detail = $client->request(Request::METHOD_GET, $this->detailLink($client->request(Request::METHOD_GET, self::RECENT_NON_PARTICIPANTS_NEWEST_FIRST), $target));

        $crawler = $client->click($detail->filter('a.action-index')->first()->link());

        self::assertResponseIsSuccessful();
        self::assertSame(['recent-user'], $this->usernames($crawler));
    }

    public function testDeletingFromTheDetailPageRemovesTheUserAndRedirectsToTheFilteredList(): void
    {
        $client = $this->createAdminClient();
        $target = $this->createUser('spam-candidate', '2026-10-10 10:00');
        $targetId = $target->getId();
        $detail = $client->request(Request::METHOD_GET, $this->detailLink($client->request(Request::METHOD_GET, self::RECENT_NON_PARTICIPANTS_NEWEST_FIRST), $target));
        $deleteLink = $detail->filter('a.action-delete');
        self::assertCount(1, $deleteLink);

        $client->request(Request::METHOD_POST, (string) $deleteLink->attr('href'), ['token' => $this->deleteToken($detail)]);

        self::assertResponseRedirects();
        $this->assertKeepsReviewState((string) $client->getResponse()->headers->get('Location'));
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::assertNull(self::getContainer()->get(UserRepository::class)->find($targetId));
    }

    public function testAfterDeletingTheFilteredListShowsTheRemainingUsers(): void
    {
        $client = $this->createAdminClient();
        $target = $this->createUser('spam-candidate', '2026-10-10 10:00');
        $this->createUser('other-recent-user', '2026-10-11 10:00');
        $detail = $client->request(Request::METHOD_GET, $this->detailLink($client->request(Request::METHOD_GET, self::RECENT_NON_PARTICIPANTS_NEWEST_FIRST), $target));
        $client->request(Request::METHOD_POST, (string) $detail->filter('a.action-delete')->attr('href'), ['token' => $this->deleteToken($detail)]);

        $crawler = $client->followRedirect();

        self::assertResponseIsSuccessful();
        self::assertSame(['other-recent-user'], $this->usernames($crawler));
    }

    public function testTheDetailPageOffersNoDeleteToHospitalOwners(): void
    {
        $client = $this->createAdminClient();
        $owner = $this->hospitalOwner();

        $crawler = $client->request(Request::METHOD_GET, $this->detailLink($client->request(Request::METHOD_GET, self::RECENT_NON_PARTICIPANTS_NEWEST_FIRST), $owner));

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('a.action-delete'));
    }

    public function testABlockedDeleteKeepsTheUserAndRedirectsToTheFilteredList(): void
    {
        $client = $this->createAdminClient();
        $owner = $this->hospitalOwner();
        $ownerId = $owner->getId();

        $this->postBlockedDelete($client, $owner);

        self::assertResponseRedirects();
        $this->assertKeepsReviewState((string) $client->getResponse()->headers->get('Location'));
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::assertInstanceOf(User::class, self::getContainer()->get(UserRepository::class)->find($ownerId));
    }

    public function testAfterABlockedDeleteTheFilteredListExplainsWhy(): void
    {
        $client = $this->createAdminClient();
        $this->postBlockedDelete($client, $this->hospitalOwner());

        $crawler = $client->followRedirect();

        self::assertStringContainsString('This account cannot be deleted', $crawler->text());
        self::assertSame(['hospital-owner'], $this->usernames($crawler));
    }

    private function clientWithTwentyTwoRecentUsers(): KernelBrowser
    {
        $client = $this->createAdminClient();
        for ($day = 1; $day <= 22; ++$day) {
            $this->createUser(\sprintf('recent-%02d', $day), \sprintf('2026-10-%02d 12:00', $day));
        }

        return $client;
    }

    private function secondPageLink(Crawler $indexPage): Crawler
    {
        $link = $indexPage->filter('.pagination a.page-link')->reduce(
            static fn (Crawler $link): bool => str_contains((string) $link->attr('href'), 'page=2'),
        );
        self::assertGreaterThan(0, $link->count(), 'Second page link exists.');

        return $link->first();
    }

    private function hospitalOwner(): User
    {
        $owner = $this->createUser('hospital-owner', '2026-10-10 10:00');
        HospitalFactory::createOne(['owner' => $owner]);

        return $owner;
    }

    /**
     * Posts the delete URL as EasyAdmin builds it from the filtered detail page, which offers no delete button.
     */
    private function postBlockedDelete(KernelBrowser $client, User $owner): void
    {
        $detailUrl = $this->detailLink($client->request(Request::METHOD_GET, self::RECENT_NON_PARTICIPANTS_NEWEST_FIRST), $owner);
        $detail = $client->request(Request::METHOD_GET, $detailUrl);
        $client->request(
            Request::METHOD_POST,
            str_replace('/admin/user/'.$owner->getId().'?', '/admin/user/'.$owner->getId().'/delete?', html_entity_decode($detailUrl)),
            ['token' => $this->deleteToken($detail)],
        );
    }

    private function deleteToken(Crawler $page): string
    {
        return (string) $page->filter('#action-confirmation-form input[name="token"]')->attr('value');
    }

    /**
     * @param list<string> $extraRoles
     */
    private function createUser(string $username, string $createdAt, array $extraRoles = []): User
    {
        return UserFactory::createOne([
            'username' => $username,
            'roles' => array_merge([UserRole::USER], $extraRoles),
            'createdAt' => new \DateTimeImmutable($createdAt),
        ]);
    }

    private function createAdmin(): User
    {
        return $this->createUser('filter-admin', '2025-01-01 00:00', [UserRole::ADMIN]);
    }

    private function createAdminClient(): KernelBrowser
    {
        $client = self::createClient();
        $client->loginUser($this->createAdmin());

        return $client;
    }

    /**
     * @return list<string>
     */
    private function usernames(Crawler $crawler): array
    {
        return array_values($crawler->filter('table tbody td[data-column="username"]')->each(
            static fn (Crawler $cell): string => trim($cell->text()),
        ));
    }

    private function detailLink(Crawler $indexPage, User $user): string
    {
        $links = $indexPage->filter('table tbody a.action-detail')->reduce(
            static fn (Crawler $link): bool => 1 === preg_match('#/admin/user/'.$user->getId().'(\?|$)#', (string) $link->attr('href')),
        );
        self::assertCount(1, $links, 'Detail link for '.$user->getUsername());

        return (string) $links->attr('href');
    }

    private function assertKeepsReviewState(string $url): void
    {
        $query = [];
        parse_str((string) parse_url(html_entity_decode($url), \PHP_URL_QUERY), $query);

        self::assertSame([
            'createdAt' => [
                'comparison' => 'between',
                'value' => '2026-10-01T00:00',
                'value2' => '2026-10-31T23:59',
            ],
            'participantPermissions' => '0',
        ], $query['filters'] ?? null, 'Filters kept in '.$url);
        self::assertSame(['createdAt' => 'DESC'], $query['sort'] ?? null, 'Sorting kept in '.$url);
    }
}
