<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Functional\Controller\Hospitals;

use App\Allocation\Domain\Enum\HospitalLocation;
use App\Allocation\Domain\Enum\HospitalSize;
use App\Allocation\Domain\Enum\HospitalTier;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Allocation\UI\Twig\HospitalListColumns;
use App\Shared\Application\DataTable\DataTablePreferenceService;
use App\Tests\Support\Security\InteractsWithAuthenticatedUser;
use App\User\Domain\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

use function Zenstruck\Foundry\Persistence\flush_after;

#[ResetDatabase]
final class ListHospitalsControllerTest extends WebTestCase
{
    use InteractsWithAuthenticatedUser;
    use Factories;

    public function testTableWithResultsIsShown(): void
    {
        // Arrange
        $client = $this->createClientAsAreaUser();
        StateFactory::createOne(['name' => 'Hessen']);
        DispatchAreaFactory::createOne();
        HospitalFactory::createOne(['name' => 'Alpha Hospital']);
        HospitalFactory::createOne(['name' => 'Zulu Hospital']);

        // Act
        $crawler = $client->request(Request::METHOD_GET, '/explore/hospital');

        // Assert
        self::assertResponseIsSuccessful();
        self::assertPageTitleContains('Listing Hospitals');
        self::assertSelectorTextContains('h2', 'Listing Hospitals');

        // Check for the table structure
        self::assertSelectorExists('table.table tbody');
        self::assertSelectorTextContains('table.table thead th:nth-child(2)', 'Name');
        self::assertSelectorTextContains('table.table thead th:nth-child(3)', 'Dispatch Area');

        // Check for table contents
        $rows = $crawler->filter('table.table tbody tr');
        self::assertCount(2, $rows);
        self::assertSelectorTextContains('#result-count', 'Showing 1-2 of 2 results.');
        self::assertSelectorTextContains('#page-result-count', 'Showing 1-2 of 2 results.');
        self::assertSelectorExists('#page-result-count[data-controller="result-count-mirror"]');

        $nameRowText = $rows->eq(0)->filter('td')->eq(1)->filter('.data-table-cell__value')->text();
        self::assertSame('Alpha Hospital', trim($nameRowText));

        $stateRow = $rows->eq(0)->filter('td')->eq(3)->filter('.data-table-cell__value')->text();
        self::assertSame('Hessen', trim($stateRow));

        $userRow = $rows->eq(0)->filter('td')->eq(7)->filter('.data-table-cell__value')->text();
        self::assertStringContainsString('area-user', trim($userRow));
    }

    public function testLastChangeShowsAvatarAndDisplayNameBelowTheDate(): void
    {
        $client = $this->createClientAsAreaUser();
        StateFactory::createOne(['name' => 'Hessen']);
        DispatchAreaFactory::createOne();
        HospitalFactory::createOne([
            'createdBy' => UserFactory::createOne(['username' => 'list-editor', 'displayName' => 'Lena Liste']),
            'updatedBy' => null,
            'updatedAt' => null,
        ]);

        $client->request(Request::METHOD_GET, '/explore/hospital');

        self::assertResponseIsSuccessful();
        // Avatar and name in table and card (#1666); the avatar is decorative, the link carries the name.
        self::assertSelectorTextSame('[data-testid="hospital-last-change-user"] .user-link > .avatar.avatar-xs[aria-hidden="true"]', 'LL');
        self::assertSelectorTextSame('[data-testid="hospital-last-change-user"] .user-link > a[title="@list-editor"]', 'Lena Liste');
    }

    public function testListUsesMobileCardsAndLabelsTheParticipationIcon(): void
    {
        $client = $this->createClientAsParticipant();
        UserFactory::createOne();
        StateFactory::createOne();
        DispatchAreaFactory::createOne();
        HospitalFactory::createOne(['name' => 'ACME Hospital']);

        $crawler = $client->request(Request::METHOD_GET, '/explore/hospital');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="data-table-cards"].data-table-cards--lg');
        $row = $crawler->filter('table.table tbody tr')->first();
        self::assertSame('ACME Hospital', trim($row->filter('td.data-table-cell--primary')->text()));
        self::assertSame('', trim($crawler->filter('table.table thead th')->first()->text()), 'The table header of the icon column stays empty.');
        self::assertSame('Participation', trim($row->filter('.data-table-cell__label')->first()->text()));
    }

    public function testParticipatingFilterBadgeUsesTranslatedValue(): void
    {
        $client = $this->createClientAsParticipant();
        StateFactory::createOne();
        DispatchAreaFactory::createOne();
        HospitalFactory::createOne(['name' => 'Participating Clinic', 'isParticipating' => true]);
        HospitalFactory::createOne(['name' => 'Catalog Clinic', 'isParticipating' => false]);

        $client->request(Request::METHOD_GET, '/explore/hospital?participating=1');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.badge.bg-blue-lt', 'Participation: Is participating');
        self::assertSelectorTextContains('table.table tbody', 'Participating Clinic');
        self::assertSelectorTextNotContains('table.table tbody', 'Catalog Clinic');
    }

    public function testHospitalAttributeFilterBadgesAreTranslatedForGermanLocale(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne([
            'username' => 'hospital-attribute-filter-de',
            'roles' => ['ROLE_USER', 'ROLE_PARTICIPANT'],
            'locale' => 'de',
        ]);
        StateFactory::createOne();
        DispatchAreaFactory::createOne();
        HospitalFactory::createOne([
            'name' => 'Großstadt Klinik',
            'tier' => HospitalTier::FULL,
            'location' => HospitalLocation::URBAN,
            'size' => HospitalSize::LARGE,
        ]);

        $client->loginUser($user);
        $crawler = $client->request(Request::METHOD_GET, sprintf(
            '/explore/hospital?tier=%s&location=%s&size=%s',
            HospitalTier::FULL->value,
            HospitalLocation::URBAN->value,
            HospitalSize::LARGE->value,
        ));

        self::assertResponseIsSuccessful();
        $filterAlert = $crawler->filter('.alert.alert-info')->text();
        self::assertStringContainsString('Versorgungsstufe: Umfassende Versorgung', $filterAlert);
        self::assertStringContainsString('Standort: Städtischer Standort', $filterAlert);
        self::assertStringContainsString('Größe: Groß', $filterAlert);
    }

    public function testDefaultViewHidesOptionalColumnsAndOffersThemInTheColumnPicker(): void
    {
        $client = $this->createClientAsParticipant();
        StateFactory::createOne();
        DispatchAreaFactory::createOne();
        HospitalFactory::createOne();

        $crawler = $client->request(Request::METHOD_GET, '/explore/hospital');

        self::assertResponseIsSuccessful();
        $headers = $crawler->filter('table.table thead th')->each(static fn (Crawler $th): string => trim($th->text()));
        self::assertContains('Dispatch Area', $headers);
        self::assertNotContains('Beds', $headers);
        self::assertNotContains('City', $headers);
        self::assertSelectorExists('[data-testid="data-table-columns"]');
        self::assertSelectorExists('form[action="/account/data-table-preferences"] input[name="tableKey"][value="'.HospitalListColumns::PREFERENCE_KEY.'"]');
        self::assertSelectorExists('form[action="/account/data-table-preferences"] input[name="visibleColumns[]"][value="beds"]:not([checked])');
        self::assertSelectorExists('form[action="/account/data-table-preferences"] input[name="visibleColumns[]"][value="name"][disabled]');
    }

    public function testColumnsFromTheUrlOverrideTheDefaultView(): void
    {
        $client = $this->createClientAsParticipant();
        StateFactory::createOne();
        DispatchAreaFactory::createOne();
        HospitalFactory::createOne(['name' => 'City Clinic', 'beds' => 321]);

        $crawler = $client->request(Request::METHOD_GET, '/explore/hospital?columns=name,beds,city');

        self::assertResponseIsSuccessful();
        $headers = array_values(array_filter(
            $crawler->filter('table.table thead th')->each(static fn (Crawler $th): string => trim($th->text())),
        ));
        self::assertSame(['Name', 'Beds', 'City'], $headers);
        self::assertStringContainsString('321', $crawler->filter('table.table tbody tr')->text());
    }

    /**
     * 30 hospitals and a saved view with three columns and 50 rows per page: the list applies both.
     */
    public function testASavedViewIsApplied(): void
    {
        $client = self::createClient();
        $participant = UserFactory::createOne(['username' => 'hospital-view-user', 'roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        StateFactory::createOne();
        DispatchAreaFactory::createOne();
        flush_after(static fn () => HospitalFactory::createMany(30));
        self::getContainer()->get(DataTablePreferenceService::class)->save($participant, HospitalListColumns::PREFERENCE_KEY, [
            'visibleColumns' => ['name', 'beds', 'tier'],
            'columnOrder' => ['beds', 'name', 'dispatchArea', 'state', 'location', 'tier', 'size', 'postalCode', 'city', 'participatingSince', 'lastChange'],
            'pageSize' => 50,
        ]);
        $client->loginUser($participant);

        $crawler = $client->request(Request::METHOD_GET, '/explore/hospital');

        self::assertResponseIsSuccessful();
        // The participation icon is not part of the picker and stays the first column.
        self::assertSame(['', 'Beds', 'Name', 'Tier'], $crawler->filter('table.table thead th')->each(static fn (Crawler $th): string => trim($th->text())));
        self::assertCount(30, $crawler->filter('table.table tbody tr'));
    }

    public function testFilterSearchAndResetKeepTheViewState(): void
    {
        $client = $this->createClientAsParticipant();
        StateFactory::createOne();
        DispatchAreaFactory::createOne();
        HospitalFactory::createOne(['tier' => HospitalTier::FULL]);

        $crawler = $client->request(
            Request::METHOD_GET,
            '/explore/hospital?tier=Full&search=klinik&sortBy=beds&orderBy=desc&limit=50&columns=name,beds&columnOrder=beds,name&page=2',
        );

        self::assertResponseIsSuccessful();

        self::assertSelectorExists('[data-testid="hospital-filters-drawer-trigger"]');
        self::assertSelectorExists('[data-testid="hospital-filters-drawer"]');
        self::assertSelectorExists('#hospital-filters .offcanvas-footer');
        self::assertSelectorExists('[data-testid="hospital-filters-cancel"]');
        self::assertSelectorExists('[data-testid="hospital-filters-apply"]');

        // The filter drawer keeps search and view state; its own selects carry the filters.
        self::assertSame(
            ['search' => 'klinik', 'sortBy' => 'beds', 'orderBy' => 'desc', 'limit' => '50', 'columns' => 'name,beds', 'columnOrder' => 'beds,name'],
            $this->hiddenFields($crawler->filter('#hospital-filter-form input[type="hidden"][data-query-state-field]')),
        );
        self::assertSelectorNotExists('#hospital-filter-form input[type="hidden"][name="tier"]');
        self::assertSelectorNotExists('#hospital-filter-form input[type="hidden"][name="page"]');
        self::assertSelectorExists('#hospital-filter-form[data-controller~="query-state"]');

        // The search form keeps filters and view state, but not the search itself or the page.
        $searchForm = $crawler->filter('form[data-turbo-frame="hospital-list"]');
        self::assertSame('query-state', explode(' ', (string) $searchForm->attr('data-controller'))[1] ?? null);
        self::assertSame([
            'tier' => 'Full',
            'sortBy' => 'beds',
            'orderBy' => 'desc',
            'limit' => '50',
            'columns' => 'name,beds',
            'columnOrder' => 'beds,name',
        ], $this->hiddenFields($searchForm->filter('input[type="hidden"]')));

        // Resetting filters (button and badge link) keeps the view, but drops filters and search.
        $view = ['sortBy' => 'beds', 'orderBy' => 'desc', 'limit' => '50', 'columns' => 'name,beds', 'columnOrder' => 'beds,name'];
        self::assertSame($view, $this->query((string) $crawler->filter('[data-testid="hospital-filters-reset"]')->attr('href')));
        self::assertSame($view, $this->query((string) $crawler->filter('[data-testid="hospital-filters-clear"]')->attr('href')));
    }

    /**
     * @return array<string, string>
     */
    private function hiddenFields(Crawler $inputs): array
    {
        return array_combine($inputs->extract(['name']), $inputs->extract(['value']));
    }

    /**
     * @return array<array-key, mixed>
     */
    private function query(string $href): array
    {
        parse_str((string) parse_url($href, \PHP_URL_QUERY), $query);

        return $query;
    }
}
