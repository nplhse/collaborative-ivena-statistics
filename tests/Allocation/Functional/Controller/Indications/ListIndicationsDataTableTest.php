<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Functional\Controller\Indications;

use App\Allocation\Infrastructure\Factory\AllocationFactory;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\IndicationGroupFactory;
use App\Allocation\Infrastructure\Factory\IndicationNormalizedFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Allocation\UI\Twig\IndicationNormalizedListColumns;
use App\Allocation\UI\Twig\IndicationRawListColumns;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Shared\Application\DataTable\DataTablePreferenceService;
use App\Tests\Support\Security\InteractsWithAuthenticatedUser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class ListIndicationsDataTableTest extends WebTestCase
{
    use InteractsWithAuthenticatedUser;

    public function testRawOccurrenceColumnShowsPrimaryPlusSecondaryCount(): void
    {
        $client = $this->createClientAsAdministrator();
        $this->allocationBasics();
        $raw = IndicationRawFactory::createOne(['code' => 7, 'name' => 'Chest pain']);
        $other = IndicationRawFactory::createOne(['code' => 8, 'name' => 'Other']);
        AllocationFactory::createMany(2, ['indicationRaw' => $raw]);
        AllocationFactory::createOne(['indicationRaw' => $other, 'secondaryIndicationRaw' => $raw]);

        $crawler = $client->request(Request::METHOD_GET, '/explore/indication?type=raw&columns=name,occurrence&sortBy=occurrence&orderBy=desc');

        self::assertResponseIsSuccessful();
        self::assertSame(['Name', 'Occurrences'], $this->headers($crawler));
        self::assertSame([['Chest pain', '3'], ['Other', '1']], $this->cells($crawler));
    }

    /**
     * The occurrences count the allocations of all hospitals (#3292). "Rare" (code 7, 1 allocation) comes before
     * "Frequent" (code 8, 2 allocations) by code; sorted by occurrences, descending, it would come last.
     */
    public function testAParticipantCannotReadOrSortByTheOccurrences(): void
    {
        $client = $this->createClientAsParticipant();
        $this->allocationBasics();
        $rare = IndicationRawFactory::createOne(['code' => 7, 'name' => 'Rare']);
        $frequent = IndicationRawFactory::createOne(['code' => 8, 'name' => 'Frequent']);
        AllocationFactory::createOne(['indicationRaw' => $rare]);
        AllocationFactory::createMany(2, ['indicationRaw' => $frequent]);

        $crawler = $client->request(Request::METHOD_GET, '/explore/indication?type=raw&columns=name,occurrence&sortBy=occurrence&orderBy=desc');

        self::assertResponseIsSuccessful();
        self::assertSame(['Name'], $this->headers($crawler));
        self::assertSame([['Rare'], ['Frequent']], $this->cells($crawler));
        self::assertSelectorNotExists('input[name="visibleColumns[]"][value="occurrence"]');
    }

    public function testNormalizedOptionalColumnsShowGroupsRawCountAndOccurrence(): void
    {
        $client = $this->createClientAsAdministrator();
        $this->allocationBasics();
        $indication = IndicationNormalizedFactory::createOne(['code' => 10, 'name' => 'Stroke', 'note' => 'Check onset time']);
        IndicationRawFactory::createMany(2, ['target' => $indication]);
        IndicationGroupFactory::createOne(['name' => 'Neurology', 'sortOrder' => 1, 'indications' => [$indication]]);
        AllocationFactory::createMany(3, ['indicationNormalized' => $indication]);

        $crawler = $client->request(Request::METHOD_GET, '/explore/indication?columns=name,note,groups,rawCount,occurrence');

        self::assertResponseIsSuccessful();
        self::assertSame(['Name', 'Note', 'Groups', 'Raw indications', 'Occurrences'], $this->headers($crawler));
        self::assertSame([['Stroke', 'Check onset time', 'Neurology', '2', '3']], $this->cells($crawler));
    }

    public function testEachTabHasItsOwnColumnPicker(): void
    {
        $client = $this->createClientAsParticipant();
        IndicationNormalizedFactory::createOne();
        IndicationRawFactory::createOne();

        $client->request(Request::METHOD_GET, '/explore/indication');
        self::assertSelectorExists(sprintf('input[name="tableKey"][value="%s"]', IndicationNormalizedListColumns::PREFERENCE_KEY));
        self::assertSelectorExists('input[name="visibleColumns[]"][value="groups"]:not([checked])');

        $client->request(Request::METHOD_GET, '/explore/indication?type=raw');
        self::assertSelectorExists(sprintf('input[name="tableKey"][value="%s"]', IndicationRawListColumns::PREFERENCE_KEY));
        self::assertSelectorExists('input[name="visibleColumns[]"][value="reviewedAt"]:not([checked])');
    }

    public function testSavedRawColumnsDoNotChangeTheNormalizedTab(): void
    {
        $client = self::createClient();
        $participant = $this->loginAsParticipant($client);
        IndicationNormalizedFactory::createOne();
        IndicationRawFactory::createOne();
        self::getContainer()->get(DataTablePreferenceService::class)->save($participant, IndicationRawListColumns::PREFERENCE_KEY, [
            'visibleColumns' => ['code', 'name'],
            'columnOrder' => ['name', 'code', 'reviewStatus', 'normalized', 'occurrence', 'reviewedAt', 'reviewedBy', 'firstMatchedAt', 'createdAt', 'lastChange', 'lastChangedBy'],
            'pageSize' => 25,
        ]);

        $crawler = $client->request(Request::METHOD_GET, '/explore/indication?type=raw');
        self::assertSame(['Name', 'Code'], $this->headers($crawler));

        $crawler = $client->request(Request::METHOD_GET, '/explore/indication');
        self::assertSame(['Code', 'Name', 'Last changed at', 'Last changed by'], $this->headers($crawler));
    }

    public function testSearchFormAndEmptyStateKeepTheViewButNotTheTab(): void
    {
        $client = $this->createClientAsParticipant();
        IndicationRawFactory::createOne(['name' => 'Fever']);

        $crawler = $client->request(Request::METHOD_GET, '/explore/indication?type=raw&search=nothing&sortBy=name&orderBy=desc&columns=name,code&page=2');

        self::assertResponseIsSuccessful();
        $searchForm = $crawler->filter('form[data-turbo-frame="indication-list"]');
        self::assertStringContainsString('query-state', (string) $searchForm->attr('data-controller'));
        $hidden = $searchForm->filter('input[type="hidden"][data-query-state-field]')->each(
            static fn (Crawler $input): array => [(string) $input->attr('name') => (string) $input->attr('value')],
        );
        self::assertSame(['sortBy' => 'name', 'orderBy' => 'desc', 'columns' => 'name,code'], array_merge(...$hidden));
        // The tab stays a field of its own.
        self::assertCount(1, $searchForm->filter('input[name="type"]'));

        $reset = (string) $crawler->filter('.empty a.btn-primary')->attr('href');
        parse_str((string) parse_url($reset, \PHP_URL_QUERY), $query);
        self::assertSame(['sortBy' => 'name', 'orderBy' => 'desc', 'columns' => 'name,code', 'type' => 'raw'], $query);
    }

    private function allocationBasics(): void
    {
        $state = StateFactory::createOne();
        DispatchAreaFactory::createOne(['state' => $state]);
        HospitalFactory::createOne();
        ImportFactory::createOne();
        SpecialityFactory::createOne();
        DepartmentFactory::createOne();
        AssignmentFactory::createOne();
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

    /**
     * @return list<list<string>>
     */
    private function cells(Crawler $crawler): array
    {
        return $crawler->filter('table.table tbody tr')->each(
            static fn (Crawler $row): array => $row->filter('td')->each(
                static fn (Crawler $cell): string => trim(preg_replace('/\s+/', ' ', ($cell->filter('.data-table-cell__value')->count() > 0 ? $cell->filter('.data-table-cell__value') : $cell)->text()) ?? ''),
            ),
        );
    }
}
