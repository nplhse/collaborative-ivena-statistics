<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Functional\Controller\Allocations;

use App\Allocation\Infrastructure\Factory\AllocationFactory;
use App\Allocation\UI\Twig\AllocationListColumns;
use App\Shared\Application\DataTable\DataTablePreferenceService;
use App\User\Domain\Factory\UserFactory;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;

use function Zenstruck\Foundry\Persistence\flush_after;

final class ListAllocationsDataTableTest extends ListAllocationsControllerTestCase
{
    public function testDefaultViewKeepsTheColumnsAndOffersTheOptionalOnes(): void
    {
        $client = $this->createClientAsAdministrator();
        $this->seedDependencies();
        AllocationFactory::createOne();

        $crawler = $client->request(Request::METHOD_GET, '/explore/allocation');

        self::assertResponseIsSuccessful();
        self::assertSame(['Timestamps', 'Age', 'Hospital', 'Indication', 'Urgency', 'Properties'], $this->headers($crawler));
        self::assertSelectorExists(sprintf('input[name="tableKey"][value="%s"]', AllocationListColumns::PREFERENCE_KEY));
        self::assertSelectorExists('input[type="checkbox"][name="visibleColumns[]"][value="speciality"]:not([checked])');
        // The row action is fixed and not part of the picker.
        self::assertSelectorNotExists('input[type="checkbox"][name="visibleColumns[]"][value="actions"]');
        self::assertCount(1, $crawler->filter('table.table tbody tr')->first()->filter('td')->last()->filter('.btn-actions a'));
    }

    public function testListUsesMobileCardsWithTheIndicationAsTitleAndADetailLink(): void
    {
        $client = $this->createClientAsAdministrator();
        $this->seedDependencies();
        AllocationFactory::createOne();

        $crawler = $client->request(Request::METHOD_GET, '/explore/allocation');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="data-table-cards"].data-table-cards--lg');
        $row = $crawler->filter('table.table tbody tr')->first();
        self::assertCount(1, $row->filter('td.data-table-cell--primary'), 'The indication is the card title.');
        self::assertCount(1, $row->filter('td.data-table-cell--title'), 'The urgency joins the title box.');
        $actions = $row->filter('td.data-table-cell--action-link');
        self::assertSame(
            $actions->filter('.btn-actions a')->attr('href'),
            $actions->filter('a[data-testid="data-table-row-link"]')->attr('href'),
            'The card link opens the same details as the table.',
        );
    }

    public function testOptionalColumnsFollowTheDefinitionOrderAndKeepTheRowActionLast(): void
    {
        $client = $this->createClientAsAdministrator();
        $this->seedDependencies();
        AllocationFactory::createOne();

        $crawler = $client->request(
            Request::METHOD_GET,
            '/explore/allocation?columns=speciality,department,assignment,occasion,secondaryTransport,gender,transportType',
        );

        self::assertResponseIsSuccessful();
        self::assertSame(
            // Without columnOrder the columns follow the definition order.
            ['Timestamps', 'Gender', 'Transport Type', 'Speciality', 'Department', 'Assignment', 'Occasion', 'Secondary transport'],
            $this->headers($crawler),
        );
        self::assertCount(1, $crawler->filter('table.table tbody tr')->first()->filter('td')->last()->filter('.btn-actions a'));
    }

    /**
     * 26 allocations and a saved page size of 25 with two columns: the list shows 25 rows in those columns.
     */
    public function testASavedViewAppliesWithoutALimitInTheUrl(): void
    {
        $client = self::createClient();
        $administrator = UserFactory::createOne(['username' => 'allocation-view-admin', 'roles' => ['ROLE_USER', 'ROLE_ADMIN']]);
        $this->seedDependencies();
        flush_after(static fn () => AllocationFactory::createMany(26));
        self::getContainer()->get(DataTablePreferenceService::class)->save($administrator, AllocationListColumns::PREFERENCE_KEY, [
            'visibleColumns' => ['timestamps', 'hospital'],
            'columnOrder' => ['timestamps', 'hospital', 'age', 'indication', 'urgency', 'properties', 'gender', 'transportType', 'speciality', 'department', 'assignment', 'occasion', 'secondaryTransport'],
            'pageSize' => 25,
        ]);
        $client->loginUser($administrator);

        $crawler = $client->request(Request::METHOD_GET, '/explore/allocation');

        self::assertResponseIsSuccessful();
        self::assertCount(25, $crawler->filter('table.table tbody tr'));
        self::assertSame(['Timestamps', 'Hospital'], $this->headers($crawler));
    }

    public function testFilterAndResetKeepTheViewButDropTheCursor(): void
    {
        $client = $this->createClientAsAdministrator();
        $this->seedDependencies();
        AllocationFactory::createOne();

        $crawler = $client->request(
            Request::METHOD_GET,
            '/explore/allocation?urgency=1&sortBy=age&orderBy=asc&limit=25&columns=hospital,speciality&cursor=abc',
        );

        self::assertResponseIsSuccessful();
        self::assertSame(
            ['sortBy' => 'age', 'orderBy' => 'asc', 'limit' => '25', 'columns' => 'hospital,speciality'],
            array_column($crawler->filter('#allocation-filter-form input[type="hidden"][data-query-state-field]')->each(
                static fn (Crawler $input): array => [(string) $input->attr('name'), (string) $input->attr('value')],
            ), 1, 0),
        );
        self::assertSelectorNotExists('#allocation-filter-form input[type="hidden"][name="cursor"]');

        $href = (string) $crawler->filter('[data-testid="allocation-filters-reset"]')->attr('href');
        parse_str((string) parse_url($href, \PHP_URL_QUERY), $query);
        self::assertSame(['sortBy' => 'age', 'orderBy' => 'asc', 'limit' => '25', 'columns' => 'hospital,speciality'], $query);
    }

    /**
     * @return list<string>
     */
    private function headers(Crawler $crawler): array
    {
        return array_values(array_filter(
            $crawler->filter('table.table thead th')->each(static fn (Crawler $th): string => trim($th->text())),
        ));
    }
}
