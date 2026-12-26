<?php

declare(strict_types=1);

namespace App\Tests\Shared\Integration\Twig\Components;

use App\Shared\Infrastructure\Pagination\CursorPaginator;
use App\Shared\Infrastructure\Pagination\ResultCount;
use App\Shared\UI\Twig\DataTable\DataTableBulkAction;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\UX\Pagination\NumberedPaginationInterface;
use Symfony\UX\Pagination\PaginatorInterface;
use Symfony\UX\Pagination\Test\PaginatorFactory;
use Symfony\UX\TwigComponent\Test\InteractsWithTwigComponents;

final class DataTableComponentTest extends KernelTestCase
{
    use InteractsWithTwigComponents;

    private const string ROW_ID = '0193f5e2-7c4a-7d1b-9a2e-3f4b5c6d7e8f';

    public function testContentBlockRemainsEscapeHatch(): void
    {
        $html = (string) $this->renderTwigComponent(
            'DataTable',
            ['title' => 'Legacy'],
            '<table class="table card-table"><tbody><tr><td>Legacy cell</td></tr></tbody></table>',
        );

        self::assertStringContainsString('Legacy', $html);
        self::assertStringContainsString('Legacy cell', $html);
        self::assertStringNotContainsString('<thead>', $html);
    }

    public function testWithheldTableKeepsItsTitleAndShowsPlaceholderRows(): void
    {
        $crawler = new Crawler((string) $this->renderTwigComponent('DataTable', [
            'title' => 'Top departments',
            'columns' => [
                ['key' => 'name', 'label' => 'label.name', 'type' => 'text'],
                ['key' => 'count', 'label' => 'label.count', 'type' => 'text'],
            ],
            'rows' => [['id' => 1, 'name' => 'Alpha', 'count' => 12]],
            'paginator' => new CursorPaginator([['name' => 'Alpha']], 25, 'next', null, null),
            'bulkActions' => [new DataTableBulkAction('delete', 'Delete', 'tabler:trash')],
            'bulkFormAction' => '/bulk',
            'bulkCsrfToken' => 'token',
            'withheld' => true,
        ]));

        self::assertSame(
            ['Top departments', 2, 0, 0, 0],
            [
                trim($crawler->filter('.card-title')->text()),
                $crawler->filter('[data-testid="data-table-withheld"] tr')->first()->filter('td')->count(),
                $crawler->filter('[data-controller="bulk-selection"]')->count(),
                $crawler->filter('#result-count')->count(),
                substr_count($crawler->filter('.card-body')->text(), 'Alpha'),
            ],
        );
    }

    public function testBulkSelectionIsOffWithoutActions(): void
    {
        $html = (string) $this->renderTwigComponent('DataTable', [
            'columns' => [['key' => 'name', 'label' => 'label.name', 'type' => 'text']],
            'rows' => [['id' => 1, 'name' => 'Alpha']],
            'bulkFormAction' => '/bulk',
            'bulkCsrfToken' => 'token',
        ]);

        self::assertStringNotContainsString('bulk-selection', $html);
        self::assertStringNotContainsString('name="ids[]"', $html);
    }

    public function testRendersBulkSelectionToolbarAndCountConfirmation(): void
    {
        $html = (string) $this->renderTwigComponent('DataTable', [
            'columns' => [['key' => 'name', 'label' => 'label.name', 'type' => 'text']],
            'rows' => [
                ['id' => 7, 'name' => 'Alpha', 'selectable' => true],
                ['id' => 8, 'name' => 'Beta', 'selectable' => false],
            ],
            'bulkActions' => [
                new DataTableBulkAction('reprocess', 'Reprocess', 'tabler:refresh'),
                new DataTableBulkAction(
                    'delete',
                    'Delete',
                    'tabler:trash',
                    'outline-danger',
                    confirmTitleOne: 'Really delete this import?',
                    confirmTitleOther: 'Really delete these %count% imports?',
                    confirmMessage: 'This cannot be undone.',
                    confirmLabel: 'Delete now',
                    confirmVariant: 'danger',
                ),
            ],
            'bulkFormAction' => '/import/bulk',
            'bulkCsrfToken' => 'csrf-value',
            'bulkId' => 'import-bulk',
            'bulkSelectableProperty' => 'selectable',
        ]);

        self::assertStringContainsString('data-controller="bulk-selection"', $html);
        self::assertStringContainsString('data-bulk-selection-selected-label-value="%count% selected"', $html);
        self::assertStringContainsString('data-testid="data-table-bulk-select-all"', $html);
        self::assertSame(1, substr_count($html, 'name="ids[]"'), 'Rows without the selectable flag get no checkbox.');
        self::assertStringContainsString('value="7"', $html);
        self::assertStringContainsString('form="import-bulk-form"', $html);
        self::assertStringContainsString('aria-label="Select row 7"', $html);

        $form = new Crawler($html)->filter('form#import-bulk-form');
        self::assertSame('post', $form->attr('method'));
        self::assertSame('/import/bulk', $form->attr('action'));
        self::assertStringContainsString('name="_token" value="csrf-value"', $html);
        self::assertMatchesRegularExpression('/type="submit"\s+name="bulk_action"\s+value="reprocess"/', $html, 'Actions without confirmation submit directly.');
        self::assertStringContainsString('data-bs-target="#import-bulk-confirm-delete"', $html);

        self::assertStringContainsString('id="import-bulk-confirm-delete"', $html);
        self::assertStringContainsString('data-count-one="Really delete this import?"', $html);
        self::assertStringContainsString('data-count-other="Really delete these %count% imports?"', $html);
        self::assertStringContainsString('This cannot be undone.', $html);
        self::assertMatchesRegularExpression('/form="import-bulk-form"\s+name="bulk_action"\s+value="delete"\s+class="btn btn-danger"/', $html);
        self::assertStringContainsString('Delete now', $html);
        self::assertStringNotContainsString('id="import-bulk-confirm-reprocess"', $html);
    }

    public function testBulkActionsShareTheHeaderWithTheSettings(): void
    {
        $crawler = new Crawler((string) $this->renderTwigComponent('DataTable', $this->pickerProps() + [
            'bulkActions' => [new DataTableBulkAction('reprocess', 'Reprocess')],
            'bulkFormAction' => '/import/bulk',
            'bulkCsrfToken' => 'token',
        ]));

        $header = $crawler->filter('[data-testid="data-table-header"]');
        self::assertCount(1, $header);
        self::assertCount(1, $crawler->filter('.card-header'), 'Selection actions and settings share one header row.');
        // Count and "clear" on the left; the actions sit right next to sort and columns.
        self::assertCount(1, $header->filter('[data-testid="data-table-bulk-selection"].d-none'));
        $toolbar = $header->filter('[data-testid="data-table-toolbar"]');
        self::assertCount(1, $toolbar->filter('[data-testid="data-table-bulk-actions"].d-none'));
        self::assertCount(1, $toolbar->filter('[data-testid="data-table-configure"]'));
        self::assertSame(
            ['data-table-bulk-actions', 'data-table-configure'],
            $toolbar->children()->each(static fn (Crawler $child): string => (string) $child->attr('data-testid')),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function settingButtons(): iterable
    {
        yield 'sort' => ['data-table-sort'];
        yield 'columns' => ['data-table-columns'];
    }

    #[DataProvider('settingButtons')]
    public function testWithBulkActionsASettingShowsItsIconOnly(string $testId): void
    {
        $crawler = new Crawler((string) $this->renderTwigComponent('DataTable', $this->pickerProps() + [
            'bulkActions' => [new DataTableBulkAction('reprocess', 'Reprocess')],
            'bulkFormAction' => '/import/bulk',
            'bulkCsrfToken' => 'token',
        ]));

        $button = $crawler->filter(\sprintf('[data-testid="data-table-header"] [data-testid="%s"]', $testId));
        self::assertCount(1, $button->filter('span.visually-hidden'));
        self::assertStringContainsString('btn-icon-only', (string) $button->attr('class'));
        self::assertNotSame('', (string) $button->attr('aria-label'));
    }

    public function testNoBulkActionsAreRenderedWithoutActions(): void
    {
        $crawler = new Crawler((string) $this->renderTwigComponent('DataTable', $this->pickerProps()));

        self::assertCount(0, $crawler->filter('[data-testid="data-table-bulk-actions"]'));
    }

    #[DataProvider('settingButtons')]
    public function testSettingsKeepTheirLabelsWithoutBulkActions(string $testId): void
    {
        $crawler = new Crawler((string) $this->renderTwigComponent('DataTable', $this->pickerProps()));

        $button = $crawler->filter(\sprintf('[data-testid="%s"]', $testId));
        self::assertCount(0, $button->filter('span.visually-hidden'));
        self::assertCount(1, $button->filter('span.data-table-toolbar__label'));
        self::assertStringNotContainsString('btn-icon-only', (string) $button->attr('class'));
    }

    public function testBulkTableWithoutSettingsStillReservesTheHeader(): void
    {
        $crawler = new Crawler((string) $this->renderTwigComponent('DataTable', [
            'columns' => [['key' => 'name', 'label' => 'label.name', 'type' => 'text']],
            'rows' => [['id' => 1, 'name' => 'Alpha']],
            'bulkActions' => [new DataTableBulkAction('reprocess', 'Reprocess')],
            'bulkFormAction' => '/bulk',
            'bulkCsrfToken' => 'token',
        ]));

        self::assertCount(1, $crawler->filter('[data-testid="data-table-header"] [data-testid="data-table-bulk-selection"]'));
        self::assertCount(1, $crawler->filter('[data-testid="data-table-header"] [data-testid="data-table-bulk-actions"]'));
        self::assertCount(0, $crawler->filter('[data-testid="data-table-configure"]'));
    }

    public function testEmptyBulkTableSpansTheSelectionColumn(): void
    {
        $html = (string) $this->renderTwigComponent('DataTable', [
            'columns' => [['key' => 'name', 'label' => 'label.name', 'type' => 'text']],
            'rows' => [],
            'bulkActions' => [new DataTableBulkAction('reprocess', 'Reprocess')],
            'bulkFormAction' => '/bulk',
            'bulkCsrfToken' => 'token',
        ]);

        self::assertStringContainsString('colspan="2"', $html);
    }

    public function testRendersEmptyStateForDeclarativeTable(): void
    {
        $html = (string) $this->renderTwigComponent('DataTable', [
            'columns' => [
                ['key' => 'name', 'label' => 'label.name', 'type' => 'text'],
            ],
            'rows' => [],
        ]);

        self::assertStringContainsString('class="table card-table"', $html);
        self::assertStringContainsString('empty-title', $html);
        self::assertStringContainsString('This list has no entries to show.', $html);
        self::assertStringNotContainsString('card-footer', $html);
        self::assertStringNotContainsString('id="result-count"', $html);
        self::assertStringNotContainsString('empty-action', $html);
    }

    /**
     * The default description belongs to the default title. It could contradict the title of the page.
     */
    public function testAnOwnEmptyTitleHasNoDefaultDescription(): void
    {
        $html = (string) $this->renderTwigComponent('DataTable', [
            'columns' => [
                ['key' => 'name', 'label' => 'label.name', 'type' => 'text'],
            ],
            'rows' => [],
            'emptyTitle' => 'No imports yet',
        ]);

        self::assertStringContainsString('No imports yet', $html);
        self::assertStringNotContainsString('empty-subtitle', $html);
    }

    public function testForwardsEmptyActionsIntoEmptyState(): void
    {
        $html = (string) $this->renderTwigComponent(
            'DataTable',
            [
                'columns' => [
                    ['key' => 'name', 'label' => 'label.name', 'type' => 'text'],
                ],
                'rows' => [],
                'emptyTitle' => 'No imports yet',
                'emptyDescription' => 'Import your first dataset.',
                'emptyIcon' => 'tabler:database-off',
            ],
            '',
            ['empty_actions' => '<a class="btn btn-primary" href="/import/new">Import data</a>'],
        );

        self::assertStringContainsString('No imports yet', $html);
        self::assertStringContainsString('Import your first dataset.', $html);
        self::assertStringContainsString('empty-action', $html);
        self::assertStringContainsString('Import data', $html);
        self::assertStringContainsString('href="/import/new"', $html);
    }

    public function testEmptyTableKeepsHiddenResultCountForHeaderMirror(): void
    {
        $html = (string) $this->renderTwigComponent('DataTable', [
            'paginator' => $this->offsetPaginator([]),
            'columns' => [
                ['key' => 'name', 'label' => 'label.name', 'type' => 'text'],
            ],
        ]);

        self::assertStringContainsString('This list has no entries to show.', $html);
        self::assertStringNotContainsString('card-footer', $html);
        self::assertStringContainsString('id="result-count"', $html);
        self::assertStringContainsString('visually-hidden', $html);
        self::assertStringContainsString('aria-hidden="true"', $html);
        self::assertStringContainsString('Showing 0-0 of 0 results.', $html);
    }

    public function testRendersBadgeCustomCellAndCursorFooter(): void
    {
        $requestStack = self::getContainer()->get(RequestStack::class);
        self::assertInstanceOf(RequestStack::class, $requestStack);
        $requestStack->push(Request::create('/explore/hospital', 'GET', [
            '_route' => 'app_explore_hospital_list',
        ]));

        $html = (string) $this->renderTwigComponent('DataTable', [
            'paginationRoute' => 'app_explore_hospital_list',
            'sortBy' => 'name',
            'orderBy' => 'asc',
            'paginator' => new CursorPaginator(
                [['name' => 'Kiel', 'location' => 'Urban']],
                25,
                'next',
                null,
                ResultCount::exact(80),
            ),
            'columns' => [
                ['key' => 'name', 'label' => 'label.name', 'type' => 'text', 'sortable' => true],
                [
                    'key' => 'location',
                    'label' => 'label.location',
                    'type' => 'badge',
                    'badgePalette' => 'hospital_location',
                    'property' => 'location',
                ],
                [
                    'key' => 'custom',
                    'label' => 'Custom',
                    'type' => 'custom',
                    'cellTemplate' => '@Shared/components/data_table/_cell_text.html.twig',
                    'property' => 'name',
                ],
            ],
        ]);

        self::assertStringContainsString('Kiel', $html);
        self::assertStringContainsString('Urban', $html);
        self::assertStringContainsString('id="result-count"', $html);
        self::assertStringContainsString('card-footer', $html);
        self::assertStringContainsString('Next', $html);
        self::assertStringContainsString('80 results across 4 pages.', $html);
    }

    /**
     * @return iterable<string, array{ResultCount, string}>
     */
    public static function resultCounts(): iterable
    {
        yield 'one row' => [ResultCount::exact(1), '1 result across 1 page.'];
        yield 'exact count' => [ResultCount::exact(195_172), '195,172 results across 7,807 pages.'];
        yield 'lower bound' => [ResultCount::moreThan(10_000), 'More than 10,000 results.'];
    }

    #[DataProvider('resultCounts')]
    public function testCursorFooterShowsTheResultCount(ResultCount $resultCount, string $expected): void
    {
        $requestStack = self::getContainer()->get(RequestStack::class);
        self::assertInstanceOf(RequestStack::class, $requestStack);
        $requestStack->push(Request::create('/explore/allocation', 'GET', [
            '_route' => 'app_explore_allocation_list',
        ]));

        $html = (string) $this->renderTwigComponent('DataTable', [
            'paginationRoute' => 'app_explore_allocation_list',
            'paginator' => new CursorPaginator([['name' => 'Kiel']], 25, 'next', null, $resultCount),
            'columns' => [
                ['key' => 'name', 'label' => 'label.name', 'type' => 'text'],
            ],
        ]);

        self::assertStringContainsString($expected, $html);
    }

    public function testCursorFooterWithoutEstimateShowsGenericCopy(): void
    {
        $requestStack = self::getContainer()->get(RequestStack::class);
        self::assertInstanceOf(RequestStack::class, $requestStack);
        $requestStack->push(Request::create('/explore/allocation', 'GET', [
            '_route' => 'app_explore_allocation_list',
        ]));

        $html = (string) $this->renderTwigComponent('DataTable', [
            'paginationRoute' => 'app_explore_allocation_list',
            'paginator' => new CursorPaginator(
                [['name' => 'Kiel']],
                25,
                'next',
            ),
            'columns' => [
                ['key' => 'name', 'label' => 'label.name', 'type' => 'text'],
            ],
        ]);

        self::assertStringContainsString('Showing results.', $html);
        self::assertStringNotContainsString('results across', $html);
        self::assertStringContainsString('id="result-count"', $html);
        self::assertStringContainsString('card-footer', $html);
    }

    public function testNativeUxCursorPaginationRendersPreviousNextFooter(): void
    {
        $requestStack = self::getContainer()->get(RequestStack::class);
        self::assertInstanceOf(RequestStack::class, $requestStack);
        $requestStack->push(Request::create('/explore/allocation', 'GET', [
            '_route' => 'app_explore_allocation_list',
        ]));

        $rows = [['id' => 1, 'name' => 'Kiel'], ['id' => 2, 'name' => 'Lübeck'], ['id' => 3, 'name' => 'Flensburg']];
        $html = (string) $this->renderTwigComponent('DataTable', [
            'paginationRoute' => 'app_explore_allocation_list',
            'paginator' => PaginatorFactory::create()
                ->cursor($rows)
                ->orderBy('id', 'ASC')
                ->context('data-table-test')
                ->perPage(2)
                ->cursor(null)
                ->paginate(),
            'columns' => [
                ['key' => 'name', 'label' => 'label.name', 'type' => 'text'],
            ],
        ]);

        self::assertStringContainsString('Lübeck', $html);
        self::assertStringNotContainsString('Flensburg', $html);
        self::assertStringContainsString('Showing results.', $html);
        self::assertMatchesRegularExpression('/href="[^"]*cursor=[^"]+"/', $html);
        self::assertStringContainsString('page-item disabled', $html, 'The first page has a disabled previous link.');
    }

    public function testEmptyCursorTableKeepsHiddenResultCountForHeaderMirror(): void
    {
        $html = (string) $this->renderTwigComponent('DataTable', [
            'paginator' => new CursorPaginator([], 25, null),
            'columns' => [
                ['key' => 'name', 'label' => 'label.name', 'type' => 'text'],
            ],
        ]);

        self::assertStringContainsString('This list has no entries to show.', $html);
        self::assertStringNotContainsString('card-footer', $html);
        self::assertStringContainsString('id="result-count"', $html);
        self::assertStringContainsString('visually-hidden', $html);
        self::assertStringContainsString('aria-hidden="true"', $html);
        self::assertStringContainsString('Showing results.', $html);
    }

    public function testRendersOffsetFooterWithRangeAndPageSize(): void
    {
        $requestStack = self::getContainer()->get(RequestStack::class);
        self::assertInstanceOf(RequestStack::class, $requestStack);
        $request = Request::create('/explore/hospital');
        $request->attributes->set('_route', 'app_explore_hospital_list');
        $request->attributes->set('_route_params', []);
        $requestStack->push($request);

        $html = (string) $this->renderTwigComponent('DataTable', [
            'paginationRoute' => 'app_explore_hospital_list',
            'paginator' => $this->offsetPaginator(array_fill(0, 10, ['name' => 'Alpha'])),
            'columns' => [
                ['key' => 'name', 'label' => 'label.name', 'type' => 'text'],
            ],
        ]);

        self::assertStringContainsString('Showing 1-10 of 10 results.', $html);
        self::assertStringContainsString('25 records', $html);
        self::assertStringContainsString('limit=50', $html);
        self::assertStringContainsString('id="result-count"', $html);
        $pageSizePos = strpos($html, '25 records');
        $countPos = strpos($html, 'Showing 1-10 of 10 results.');
        self::assertNotFalse($pageSizePos);
        self::assertNotFalse($countPos);
        self::assertLessThan($countPos, $pageSizePos);
        self::assertStringContainsString('flex-wrap gap-3', $html);
    }

    public function testNumberedFooterSitsAtTheTrailingEdge(): void
    {
        $requestStack = self::getContainer()->get(RequestStack::class);
        self::assertInstanceOf(RequestStack::class, $requestStack);
        $request = Request::create('/explore/hospital', 'GET', ['page' => '1']);
        $request->attributes->set('_route', 'app_explore_hospital_list');
        $request->attributes->set('_route_params', []);
        $requestStack->push($request);

        $html = (string) $this->renderTwigComponent('DataTable', [
            'paginationRoute' => 'app_explore_hospital_list',
            'paginator' => $this->offsetPaginator(array_fill(0, 30, ['name' => 'Alpha']), 10),
            'columns' => [
                ['key' => 'name', 'label' => 'label.name', 'type' => 'text'],
            ],
        ]);

        self::assertStringContainsString('Showing 1-10 of 30 results.', $html);
        self::assertStringContainsString('class="ux-pagination-bootstrap ms-auto"', $html);
        self::assertStringContainsString('class="pagination m-0"', $html);
        self::assertMatchesRegularExpression(
            '/id="result-count".*ux-pagination-bootstrap ms-auto/s',
            $html,
        );
    }

    public function testRendersOptInColumnPickerAndAccessibleSortState(): void
    {
        $requestStack = self::getContainer()->get(RequestStack::class);
        self::assertInstanceOf(RequestStack::class, $requestStack);
        $request = Request::create('/explore/hospital', 'GET', ['columns' => 'name']);
        $request->attributes->set('_route', 'app_explore_hospital_list');
        $request->attributes->set('_route_params', []);
        $requestStack->push($request);

        $html = (string) $this->renderTwigComponent('DataTable', [
            'title' => 'Hospitals',
            'columnVisibilityEnabled' => true,
            'paginationRoute' => 'app_explore_hospital_list',
            'sortBy' => 'name',
            'orderBy' => 'desc',
            'rows' => [['name' => 'Kiel', 'location' => 'Urban']],
            'columns' => [
                ['key' => 'name', 'label' => 'label.name', 'sortable' => true, 'required' => true],
                ['key' => 'location', 'label' => 'label.location', 'configurable' => true],
            ],
        ]);

        self::assertStringContainsString('role="menuitemcheckbox"', $html);
        self::assertStringContainsString('aria-sort="descending"', $html);
        self::assertStringContainsString('scope="col"', $html);
        self::assertStringContainsString('data-testid="data-table-configure"', $html);
        // Regular-size header buttons, as tall as the search field beside them (#954).
        self::assertMatchesRegularExpression('/class="btn-group"\s+role="group"[^>]*data-testid="data-table-configure"/s', $html);
        self::assertStringContainsString('data-testid="data-table-columns"', $html);
        self::assertStringContainsString('data-testid="data-table-sort"', $html);
        self::assertStringNotContainsString('data-testid="data-table-reset"', $html);
        self::assertMatchesRegularExpression('/data-testid="data-table-sort".*data-testid="data-table-columns"/s', $html);
        self::assertStringContainsString('btn-outline-secondary', $html);
        self::assertStringContainsString('data-table-popover', $html);
        self::assertStringContainsString('data-testid="data-table-sort-form"', $html);
        self::assertStringContainsString('Choose the sort column, direction, and page size.', $html);
        self::assertStringContainsString('Select columns and arrange their left-to-right order.', $html);
        self::assertStringContainsString('name="sortBy"', $html);
        self::assertStringContainsString('name="orderBy"', $html);
        self::assertStringContainsString('name="limit"', $html);
        self::assertStringContainsString('Ascending', $html);
        self::assertStringContainsString('Descending', $html);
        self::assertStringContainsString('Results per page', $html);
        self::assertStringContainsString('Apply', $html);
        self::assertStringContainsString('aria-label="Sort"', $html);
        self::assertStringContainsString('aria-label="Columns"', $html);
        self::assertStringContainsString('Kiel', $html);
        self::assertStringNotContainsString('Urban', $html);
    }

    public function testToolbarBlockRendersBothViewButtons(): void
    {
        $html = (string) $this->renderTwigComponent(
            'DataTable',
            [
                'title' => 'Hospitals',
                'columnVisibilityEnabled' => true,
                'rows' => [['name' => 'Kiel']],
                'columns' => [
                    ['key' => 'name', 'label' => 'label.name', 'required' => true],
                    ['key' => 'location', 'label' => 'label.location', 'configurable' => true],
                ],
            ],
            '',
            ['toolbar' => '<div class="btn-group" data-testid="stats-closure-table-view"><a class="btn btn-icon btn-outline-secondary" href="/events">Events</a><a class="btn btn-icon btn-outline-secondary" href="/intervals">Intervals</a></div>'],
        );

        self::assertStringContainsString('href="/events"', $html);
        self::assertStringContainsString('href="/intervals"', $html);
        self::assertStringContainsString('data-testid="stats-closure-table-view"', $html);
        self::assertMatchesRegularExpression('/data-testid="stats-closure-table-view".*href="\\/events".*href="\\/intervals"/s', $html);
    }

    public function testColumnPickerRemainsAbsentForExistingConfiguration(): void
    {
        $html = (string) $this->renderTwigComponent('DataTable', [
            'title' => 'Hospitals',
            'rows' => [['name' => 'Kiel']],
            'columns' => [
                ['key' => 'name', 'label' => 'label.name'],
            ],
        ]);

        self::assertStringNotContainsString('role="menuitemcheckbox"', $html);
    }

    public function testRendersPersistentOrderedColumnForm(): void
    {
        $html = (string) $this->renderTwigComponent('DataTable', [
            'title' => 'Hospitals',
            'columnVisibilityEnabled' => true,
            'columnOrderingEnabled' => true,
            'visibleColumnKeys' => ['location'],
            'columnOrder' => ['location', 'name'],
            'preferenceKey' => 'test.hospitals',
            'preferenceSaveUrl' => '/account/data-table-preferences',
            'preferenceCsrfToken' => 'csrf',
            'preferenceReturnUrl' => '/explore/hospitals?scope=public',
            'rows' => [['name' => 'Kiel', 'location' => 'Urban']],
            'columns' => [
                ['key' => 'name', 'label' => 'label.name', 'sortable' => true, 'required' => true],
                ['key' => 'location', 'label' => 'label.location', 'configurable' => true],
            ],
        ]);

        self::assertStringContainsString('data-controller="data-table-columns"', $html);
        self::assertStringContainsString('#1', $html);
        self::assertStringContainsString('#2', $html);
        self::assertMatchesRegularExpression('/name="columnOrder\\[\\]" value="location".*name="columnOrder\\[\\]" value="name"/s', $html);
        self::assertMatchesRegularExpression('/name="visibleColumns\\[\\]"[^>]*value="location"|value="location"[^>]*name="visibleColumns\\[\\]"/', $html);
        self::assertStringContainsString('name="action" value="reset-columns"', $html);
        self::assertStringContainsString('name="action" value="reset-sort"', $html);
        self::assertStringContainsString('name="action" value="save"', $html);
        self::assertMatchesRegularExpression('/<th[^>]*>.*Location.*<th[^>]*>.*Name/s', $html);
    }

    public function testScrollLayoutKeepsThePlainTableMarkup(): void
    {
        $html = (string) $this->renderTwigComponent('DataTable', $this->pickerProps() + ['mobilePrimaryColumn' => 'name']);

        self::assertStringNotContainsString('data-table-cards', $html);
        self::assertStringNotContainsString('data-table-cell__label', $html);
        self::assertStringNotContainsString('data-table-cell--primary', $html);
        self::assertStringNotContainsString('role="table"', $html);
        self::assertStringNotContainsString('role="cell"', $html);
    }

    public function testCardsLabelEveryVisibleCellInColumnOrder(): void
    {
        $crawler = new Crawler((string) $this->renderTwigComponent('DataTable', [
            'mobileLayout' => 'cards',
            'columnVisibilityEnabled' => true,
            'columnOrderingEnabled' => true,
            'visibleColumnKeys' => ['location', 'dispatch'],
            'columnOrder' => ['dispatch', 'name', 'location', 'state'],
            'rows' => [['name' => 'Kiel', 'location' => 'Urban', 'dispatch' => 'Nord', 'state' => 'SH']],
            'columns' => [
                ['key' => 'name', 'label' => 'label.name', 'required' => true],
                ['key' => 'location', 'label' => 'label.location', 'configurable' => true],
                ['key' => 'dispatch', 'label' => 'label.dispatch_area', 'configurable' => true],
                ['key' => 'state', 'label' => 'label.state', 'configurable' => true],
            ],
        ]));

        self::assertCount(1, $crawler->filter('[data-testid="data-table-cards"] table[role="table"]'));
        self::assertCount(2, $crawler->filter('[role="rowgroup"]'));
        $headers = $crawler->filter('thead th[role="columnheader"]')->each(static fn (Crawler $th): string => trim($th->text()));
        $cells = $crawler->filter('tbody td[role="cell"]');
        $labels = $cells->each(static fn (Crawler $td): string => trim($td->filter('.data-table-cell__label')->text()));
        $values = $cells->each(static fn (Crawler $td): string => trim($td->filter('.data-table-cell__value')->text()));

        self::assertSame(['Dispatch Area', 'Name', 'Location'], $headers);
        self::assertSame($headers, $labels, 'Labels follow the visible columns and their order.');
        self::assertSame(['Nord', 'Kiel', 'Urban'], $values);
        self::assertCount(3, $crawler->filter('.data-table-cell__label[aria-hidden="true"]'), 'Headers announce the column; labels stay silent.');
        self::assertStringNotContainsString('SH', $crawler->filter('tbody')->html(), 'Hidden columns get no card field.');
    }

    public function testCardsUseTheMdBreakpointByDefault(): void
    {
        $default = new Crawler((string) $this->renderTwigComponent('DataTable', $this->cardProps()));

        self::assertSame(
            'table-responsive data-table-cards data-table-cards--md',
            $default->filter('[data-testid="data-table-cards"]')->attr('class'),
        );
    }

    public function testCardsBreakpointBecomesAContainerClass(): void
    {
        $wide = new Crawler((string) $this->renderTwigComponent('DataTable', $this->cardProps() + ['mobileBreakpoint' => 'lg']));

        self::assertCount(1, $wide->filter('[data-testid="data-table-cards"].data-table-cards--lg'));
    }

    /**
     * @return array<string, mixed>
     */
    private function cardProps(): array
    {
        return [
            'mobileLayout' => 'cards',
            'columns' => [['key' => 'name', 'label' => 'label.name']],
            'rows' => [['name' => 'Kiel']],
        ];
    }

    public function testCardsShowTheTitleAndActionsWithoutLabels(): void
    {
        $crawler = new Crawler((string) $this->renderTwigComponent('DataTable', [
            'mobileLayout' => 'cards',
            'mobilePrimaryColumn' => 'name',
            'rows' => [['publicId' => '0193f5e2-7c4a-7d1b-9a2e-3f4b5c6d7e8f', 'name' => 'Kiel', 'participating' => true, 'location' => 'Urban']],
            'columns' => [
                ['key' => 'participating', 'label' => '', 'type' => 'boolean'],
                ['key' => 'name', 'label' => 'label.name', 'sortable' => true],
                ['key' => 'location', 'label' => 'label.location'],
                ['key' => 'actions', 'label' => '', 'type' => 'actions', 'route' => 'app_explore_hospital_show', 'routeParams' => ['publicId' => 'publicId']],
            ],
        ]));

        $title = $crawler->filter('td.data-table-cell--primary');
        self::assertCount(1, $title);
        self::assertSame('Kiel', trim($title->text()));
        self::assertCount(0, $title->filter('.data-table-cell__label'));

        $actions = $crawler->filter('td.data-table-cell--action-link');
        self::assertCount(1, $actions, 'A single detail action becomes a link, not a menu.');
        self::assertCount(0, $actions->filter('.data-table-cell__label'));
        self::assertCount(0, $actions->filter('.data-table-actions-menu'));
        self::assertCount(1, $actions->filter('.data-table-cell__value a.btn-action[href]'), 'The table keeps the inline action.');
        $link = $actions->filter('a[data-testid="data-table-row-link"]');
        self::assertSame('View details', trim($link->text()));
        self::assertSame($actions->filter('.data-table-cell__value a')->attr('href'), $link->attr('href'));

        self::assertCount(1, $crawler->filter('tbody .data-table-cell__label'), 'Only the location gets a label.');
        self::assertCount(1, $crawler->filter('[data-testid="data-table-sort"]'), 'Cards bring the sort menu without the column picker.');
    }

    public function testBooleanCellsNameTheirValueForScreenReaders(): void
    {
        $crawler = new Crawler((string) $this->renderTwigComponent('DataTable', [
            'rows' => [['participating' => true], ['participating' => false]],
            'columns' => [['key' => 'participating', 'label' => 'label.name', 'type' => 'boolean']],
        ]));

        self::assertSame(['Yes', 'No'], $crawler->filter('tbody td .visually-hidden')->each(static fn (Crawler $text): string => trim($text->text())));
    }

    public function testTheIconLinkIsNamedAfterTheRecordWhenAColumnNamesIt(): void
    {
        $crawler = new Crawler((string) $this->renderTwigComponent('DataTable', [
            'rows' => [['publicId' => '0193f5e2-7c4a-7d1b-9a2e-3f4b5c6d7e8f', 'name' => 'Kiel']],
            'columns' => [
                ['key' => 'named', 'label' => '', 'type' => 'actions', 'route' => 'app_explore_hospital_show', 'routeParams' => ['publicId' => 'publicId'], 'actionNameProperty' => 'name'],
                ['key' => 'plain', 'label' => '', 'type' => 'actions', 'route' => 'app_explore_hospital_show', 'routeParams' => ['publicId' => 'publicId']],
            ],
        ]));

        self::assertSame(
            ['Show details of Kiel', 'Show details'],
            $crawler->filter('tbody a.btn-action .visually-hidden')->each(static fn (Crawler $text): string => trim($text->text())),
        );
    }

    public function testRowActionsShowThePrimaryActionAndPutTheOthersIntoTheMenu(): void
    {
        $row = $this->renderRowActions(['publicId' => self::ROW_ID, 'name' => 'Kiel', 'editable' => true]);

        $primary = $row->filter('td:last-child a.btn');
        self::assertSame('/explore/hospital/'.self::ROW_ID.'?from=list', $primary->attr('href'));
        self::assertSame('Review', trim($primary->text()));
        self::assertSame('Review: Kiel', $primary->attr('aria-label'));
        self::assertSame(['Edit', 'Show'], $row->filter('td:last-child .dropdown-item')->each(static fn (Crawler $item): string => trim($item->text())));
        self::assertSame('More actions: Kiel', $row->filter('td:last-child button')->attr('aria-label'));
    }

    public function testARowDoesNotOfferAnActionThatIsNotVisibleForIt(): void
    {
        $row = $this->renderRowActions(['publicId' => self::ROW_ID, 'name' => 'Kiel', 'editable' => false]);

        self::assertSame(['Show'], $row->filter('.dropdown-item')->each(static fn (Crawler $item): string => trim($item->text())));
    }

    public function testARowWithoutAnyActionShowsNoButtonAndNoMenu(): void
    {
        $row = $this->renderRowActions(['publicId' => null, 'name' => 'Kiel', 'editable' => true]);

        self::assertCount(2, $row->filter('td'), 'The cell stays, so the columns keep their place.');
        self::assertCount(0, $row->filter('a, button'));
    }

    public function testATableWithTwoPrimaryRowActionsIsRejected(): void
    {
        $action = ['label' => 'Review', 'icon' => 'tabler:clipboard-check', 'route' => 'app_explore_hospital_show', 'routeParams' => ['publicId' => 'publicId'], 'primary' => true];

        $this->expectExceptionMessageIsOrContains('at most one primary action');

        $this->renderTwigComponent('DataTable', [
            'rows' => [['publicId' => self::ROW_ID, 'name' => 'Kiel']],
            'columns' => [['key' => 'name', 'label' => 'label.name']],
            'rowActions' => [['key' => 'first', ...$action], ['key' => 'second', ...$action]],
        ]);
    }

    public function testCardsMenuCollectsEveryActionColumn(): void
    {
        $crawler = new Crawler((string) $this->renderTwigComponent('DataTable', [
            'mobileLayout' => 'cards',
            'mobilePrimaryColumn' => 'name',
            'rows' => [['publicId' => '0193f5e2-7c4a-7d1b-9a2e-3f4b5c6d7e8f', 'name' => 'Kiel', 'review' => 'Review now']],
            'columns' => [
                ['key' => 'name', 'label' => 'label.name'],
                ['key' => 'show', 'label' => '', 'type' => 'actions', 'actionLabel' => 'Open', 'route' => 'app_explore_hospital_show', 'routeParams' => ['publicId' => 'publicId']],
                ['key' => 'review', 'label' => '', 'type' => 'text', 'mobileAction' => true],
            ],
        ]));

        self::assertCount(1, $crawler->filter('td.data-table-cell--actions'), 'The first action cell holds the menu.');
        self::assertCount(1, $crawler->filter('td.data-table-cell--actions-extra'), 'Further action cells are hidden in cards.');
        self::assertCount(1, $crawler->filter('.data-table-actions-menu'));
        self::assertSame(
            ['Open', 'Review now'],
            $crawler->filter('.data-table-actions-menu .dropdown-menu > *')->each(static fn (Crawler $item): string => trim($item->text())),
        );
        self::assertCount(0, $crawler->filter('tbody .data-table-cell__label'), 'Action columns get no card label.');
    }

    public function testCardsUseTheMobileLabelForColumnsWithoutHeader(): void
    {
        $crawler = new Crawler((string) $this->renderTwigComponent('DataTable', [
            'mobileLayout' => 'cards',
            'rows' => [['participating' => true]],
            'columns' => [
                ['key' => 'participating', 'label' => '', 'type' => 'boolean', 'mobileLabel' => 'label.is_participating'],
            ],
        ]));

        self::assertSame('', trim($crawler->filter('thead th')->text()), 'The table header stays empty.');
        self::assertSame('Participation', trim($crawler->filter('tbody .data-table-cell__label')->text()));
    }

    public function testCardsGroupTitlePartsAndOrderTheFields(): void
    {
        $crawler = new Crawler((string) $this->renderTwigComponent('DataTable', [
            'mobileLayout' => 'cards',
            'mobilePrimaryColumn' => 'indication',
            'mobileTitleColumns' => ['urgency'],
            'mobileColumnOrder' => ['hospital', 'age'],
            'rows' => [['times' => '10:00', 'age' => '42', 'hospital' => 'Kiel', 'indication' => 'Stroke', 'urgency' => 'Emergency']],
            'columns' => [
                ['key' => 'times', 'label' => 'Times', 'mobileLabel' => false],
                ['key' => 'age', 'label' => 'Age'],
                ['key' => 'hospital', 'label' => 'label.hospital'],
                ['key' => 'indication', 'label' => 'label.indication'],
                ['key' => 'urgency', 'label' => 'label.urgency'],
            ],
        ]));

        $row = $crawler->filter('tbody tr')->first();
        $title = $row->filter('td.data-table-cell--title');
        self::assertSame('Emergency', trim($title->text()), 'The urgency joins the title box without a label.');
        self::assertSame('grid-row: 2', $title->attr('style'));
        self::assertSame('order: -2', $row->filter('td')->eq(2)->attr('style'), 'The hospital comes first.');
        self::assertSame('order: -1', $row->filter('td')->eq(1)->attr('style'), 'The age comes second.');
        self::assertNull($row->filter('td')->eq(0)->attr('style'), 'Other fields keep the table order.');
        self::assertSame(
            ['Age', 'Hospital'],
            $row->filter('.data-table-cell__label')->each(static fn (Crawler $label): string => trim($label->text())),
            'mobileLabel: false drops the label of the times.',
        );
    }

    public function testCardsKeepSelectPageVisibleAndRowCheckboxes(): void
    {
        $crawler = new Crawler((string) $this->renderTwigComponent('DataTable', [
            'mobileLayout' => 'cards',
            'mobilePrimaryColumn' => 'name',
            'columns' => [['key' => 'name', 'label' => 'label.name', 'type' => 'text']],
            'rows' => [['id' => 7, 'name' => 'Alpha']],
            'bulkActions' => [new DataTableBulkAction('reprocess', 'Reprocess')],
            'bulkFormAction' => '/bulk',
            'bulkCsrfToken' => 'token',
        ]));

        $selectPage = $crawler->filter('thead th.data-table-cell--select label.data-table-select-page');
        self::assertCount(1, $selectPage);
        self::assertCount(1, $selectPage->filter('input[data-bulk-selection-target="toggle"]'));
        self::assertSame('Select all rows on this page', trim($selectPage->filter('.data-table-cell__label')->text()));
        self::assertCount(1, $crawler->filter('tbody td.data-table-cell--select input[name="ids[]"][value="7"]'));
    }

    public function testCardsRenderTheEmptyStateAsAPlainRow(): void
    {
        $crawler = new Crawler((string) $this->renderTwigComponent('DataTable', [
            'mobileLayout' => 'cards',
            'mobilePrimaryColumn' => 'name',
            'columns' => [['key' => 'name', 'label' => 'label.name', 'type' => 'text']],
            'rows' => [],
        ]));

        $row = $crawler->filter('tbody tr.data-table-row--empty');
        self::assertCount(1, $row);
        self::assertCount(1, $row->filter('.empty-title'));
        self::assertCount(0, $crawler->filter('tbody .data-table-cell__label'));
    }

    #[DataProvider('offsetPrintNoteCases')]
    public function testOffsetPaginationNamesTheCurrentPageInPrintOnlyWhenThereAreMorePages(int $records, int $pageSize, bool $expected): void
    {
        $crawler = new Crawler((string) $this->renderTwigComponent('DataTable', [
            'columns' => [['key' => 'name', 'label' => 'label.name', 'type' => 'text']],
            'rows' => [['name' => 'Alpha']],
            'paginator' => $this->offsetPaginator(array_fill(0, $records, ['name' => 'Alpha']), $pageSize),
        ]));

        self::assertCount($expected ? 1 : 0, $crawler->filter('[data-testid="data-table-print-note"]'));
    }

    /**
     * @return iterable<string, array{int, int, bool}>
     */
    public static function offsetPrintNoteCases(): iterable
    {
        yield 'fewer records than one page' => [5, 10, false];
        yield 'exactly one full page' => [10, 10, false];
        yield 'one record on a second page' => [11, 10, true];
        yield 'three pages' => [30, 10, true];
    }

    #[DataProvider('cursorPrintNoteCases')]
    public function testCursorPaginationNamesTheCurrentPageInPrintOnlyWhenThereAreMorePages(?string $next, ?string $previous, bool $expected): void
    {
        $crawler = new Crawler((string) $this->renderTwigComponent('DataTable', [
            'columns' => [['key' => 'name', 'label' => 'label.name', 'type' => 'text']],
            'rows' => [['name' => 'Alpha']],
            'paginator' => new CursorPaginator([['name' => 'Alpha']], 25, $next, $previous),
        ]));

        self::assertCount($expected ? 1 : 0, $crawler->filter('[data-testid="data-table-print-note"]'));
    }

    /**
     * @return iterable<string, array{?string, ?string, bool}>
     */
    public static function cursorPrintNoteCases(): iterable
    {
        yield 'only page' => [null, null, false];
        yield 'first of several pages' => ['next', null, true];
        yield 'middle page' => ['next', 'previous', true];
        yield 'last page' => [null, 'previous', true];
    }

    /**
     * A table with a sort menu and a column picker.
     *
     * @return array<string, mixed>
     */
    private function pickerProps(): array
    {
        return [
            'columnVisibilityEnabled' => true,
            'rows' => [['id' => 1, 'name' => 'Kiel', 'location' => 'Urban']],
            'columns' => [
                ['key' => 'name', 'label' => 'label.name', 'sortable' => true, 'required' => true],
                ['key' => 'location', 'label' => 'label.location', 'configurable' => true],
            ],
        ];
    }

    /**
     * @param list<array<string, mixed>> $results
     *
     * @return NumberedPaginationInterface<mixed>
     */
    private function offsetPaginator(array $results, int $pageSize = 25): NumberedPaginationInterface
    {
        $paginator = self::getContainer()->get(PaginatorInterface::class);
        self::assertInstanceOf(PaginatorInterface::class, $paginator);

        return $paginator->query($results)->perPage($pageSize)->paginate();
    }

    #[TestWith([2, 'h2'])]
    #[TestWith([3, 'h3'])]
    #[TestWith([4, 'h4'])]
    #[TestWith([1, 'h2'])]
    #[TestWith([5, 'h2'])]
    public function testTheHeadingLevelChangesTheElementAndNotTheLook(int $level, string $tag): void
    {
        $title = $this->renderTwigComponent('DataTable', ['title' => 'Imports', 'headingLevel' => $level])->crawler()->filter('.card-title');

        self::assertSame([$tag, 'card-title'], [$title->nodeName(), $title->attr('class')]);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function renderRowActions(array $row): Crawler
    {
        $route = ['route' => 'app_explore_hospital_show', 'routeParams' => ['publicId' => 'publicId']];

        return new Crawler((string) $this->renderTwigComponent('DataTable', [
            'rows' => [$row],
            'columns' => [['key' => 'name', 'label' => 'label.name']],
            'rowNameProperty' => 'name',
            'rowActions' => [
                ['key' => 'edit', 'label' => 'Edit', 'icon' => 'tabler:pencil', 'visibleProperty' => 'editable', ...$route],
                ['key' => 'review', 'label' => 'Review', 'icon' => 'tabler:clipboard-check', 'primary' => true, 'query' => ['from' => 'list'], ...$route],
                ['key' => 'show', 'label' => 'Show', 'icon' => 'tabler:eye', ...$route],
            ],
        ]))->filter('tbody tr');
    }
}
