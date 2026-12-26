<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\UI\Twig\Components;

use App\Shared\Infrastructure\Pagination\CursorPaginator;
use App\Shared\Infrastructure\Pagination\ResultCount;
use App\Shared\UI\Twig\Components\DataTable;
use App\Shared\UI\Twig\DataTable\BadgePalette;
use App\Shared\UI\Twig\DataTable\DataTableColumn;
use App\Shared\UI\Twig\DataTable\DataTableMobileBreakpoint;
use App\Shared\UI\Twig\DataTable\DataTableMobileLayout;
use App\Shared\UI\Twig\DataTable\DataTableValueResolver;
use App\Tests\Shared\Doubles\FixedPathUrlGenerator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\UX\Pagination\CursorPagination;
use Symfony\UX\Pagination\Test\PaginatorFactory;

final class DataTableTest extends TestCase
{
    // Visible columns and sort links

    public function testHidesInvisibleColumns(): void
    {
        $table = $this->table(Request::create('/explore/state'));
        $table->columns = [
            ['key' => 'name', 'label' => 'Name', 'sortable' => true],
            ['key' => 'hidden', 'label' => 'Hidden', 'visible' => false],
        ];

        $visible = $table->getVisibleColumns();

        self::assertSame(['name'], $this->keys($visible));
    }

    public function testSortUrlTogglesTheDirectionAndKeepsTheFiltersButNotThePage(): void
    {
        $table = $this->table(Request::create('/explore/state', 'GET', ['search' => 'sh', 'page' => '2']));
        $table->paginationRoute = 'app_explore_state_list';
        $table->sortBy = 'name';
        $table->orderBy = 'asc';

        $url = $table->sortUrl(DataTableColumn::fromArray(['key' => 'name', 'label' => 'Name', 'sortable' => true]));

        self::assertStringContainsString('/explore/state?', $url);
        self::assertStringContainsString('sortBy=name', $url);
        self::assertStringContainsString('orderBy=desc', $url);
        self::assertStringContainsString('search=sh', $url);
        self::assertStringNotContainsString('page=', $url);
    }

    public function testSortUrlFallsBackToTheRouteOfTheCurrentRequest(): void
    {
        $request = Request::create('/explore/state');
        $request->attributes->set('_route', 'app_explore_state_list');
        $request->attributes->set('_route_params', 'invalid');
        $table = $this->table($request);
        $table->paginationRoute = '';

        $url = $table->sortUrl($this->sortableNameColumn());

        self::assertStringContainsString('sortBy=name', $url);
    }

    public function testSortUrlWithoutAnyRouteIsAPlaceholder(): void
    {
        $request = Request::create('/explore/state');
        $request->attributes->set('_route', '');
        $table = $this->table($request);
        $table->paginationRoute = '';

        $url = $table->sortUrl($this->sortableNameColumn());

        self::assertSame('#', $url);
    }

    public function testSortUrlWithoutRequestIsAPlaceholder(): void
    {
        $table = $this->tableWithoutRequest();

        $url = $table->sortUrl($this->sortableNameColumn());

        self::assertSame('#', $url);
    }

    // Turbo frame and page size links

    public function testTurboFrameIsAppliedToPaginationLinks(): void
    {
        $table = $this->table(Request::create('/statistics/closure-analytics/events/1'));
        $table->turboFrame = 'stats-closure-event-assignments';

        $attributes = $table->getTurboPaginationLinkAttributes();

        self::assertSame(['data-turbo-frame' => 'stats-closure-event-assignments'], $attributes);
    }

    public function testPageSizeLinksUseTheConfiguredPageParameter(): void
    {
        $table = $this->table(Request::create('/statistics/closure-analytics/events/1', 'GET', ['tab' => 'course', 'assignmentPage' => '2']));
        $table->paginationRoute = 'app_stats_closure_analytics_event';
        $table->turboFrame = 'stats-closure-event-assignments';
        $table->pageParam = 'assignmentPage';

        $links = $table->getPageSizeLinks();

        self::assertNotEmpty($links);
        self::assertStringContainsString('assignmentPage=1', $links[0]['url']);
    }

    public function testPageSizeLinksMarkThePageSizeOfTheCursorPaginator(): void
    {
        $table = $this->table(Request::create('/explore/state', 'GET', ['page' => '2']));
        $table->paginationRoute = 'app_explore_state_list';
        $table->paginator = new CursorPaginator([['name' => 'Kiel']], 50, 'next');

        $links = $table->getPageSizeLinks();

        self::assertCount(3, $links);
        self::assertTrue($links[1]['active']);
        self::assertStringContainsString('limit=50', $links[1]['url']);
    }

    public function testOffsetPageSizeLinksStartAtTheFirstPage(): void
    {
        $table = $this->table(Request::create('/explore/state'));
        $table->paginationRoute = 'app_explore_state_list';

        $links = $table->getPageSizeLinks();

        self::assertStringContainsString('page=1', $links[0]['url']);
    }

    // Column visibility

    public function testColumnsHiddenByDefaultAreNotVisible(): void
    {
        $table = $this->closureColumnsTable(columnVisibilityEnabled: false);

        $visible = $table->getVisibleColumns();

        self::assertSame(['start', 'hospital'], $this->keys($visible));
    }

    public function testColumnVisibilityIsOptIn(): void
    {
        $table = $this->closureColumnsTable(columnVisibilityEnabled: false);

        $shown = $table->getShouldShowColumnVisibility();

        self::assertFalse($shown);
    }

    public function testEnabledColumnVisibilityShowsThePicker(): void
    {
        $table = $this->closureColumnsTable(columnVisibilityEnabled: true);

        $shown = $table->getShouldShowColumnVisibility();

        self::assertTrue($shown);
    }

    public function testColumnVisibilityChoicesListOnlyRequiredAndConfigurableColumns(): void
    {
        $table = $this->closureColumnsTable(columnVisibilityEnabled: true);

        $choices = $table->getColumnVisibilityChoices();

        self::assertCount(3, $choices);
    }

    public function testAColumnVisibilityChoiceKeepsTheQueryStateExceptThePage(): void
    {
        $table = $this->closureColumnsTable(columnVisibilityEnabled: true);

        $hospitalChoice = $table->getColumnVisibilityChoices()[1];

        self::assertStringContainsString('columns=', $hospitalChoice['url']);
        self::assertStringContainsString('scope=hospital', $hospitalChoice['url']);
        self::assertStringContainsString('period=month', $hospitalChoice['url']);
        self::assertStringNotContainsString('page=', $hospitalChoice['url']);
    }

    /**
     * @param string|list<string> $columns
     * @param list<string>        $expectedKeys
     */
    #[DataProvider('requestedColumnsProvider')]
    public function testColumnVisibilityAcceptsOnlyConfiguredKeysAndKeepsRequiredColumns(string|array $columns, array $expectedKeys): void
    {
        $table = $this->table(Request::create('/statistics/closures', 'GET', ['columns' => $columns]));
        $table->columnVisibilityEnabled = true;
        $table->columns = [
            ['key' => 'start', 'label' => 'Start', 'required' => true],
            ['key' => 'hospital', 'label' => 'Hospital', 'configurable' => true],
            ['key' => 'reason', 'label' => 'Reason', 'configurable' => true, 'visible' => false],
            ['key' => 'internal', 'label' => 'Internal', 'visible' => false],
        ];

        $visible = $table->getVisibleColumns();

        self::assertSame($expectedKeys, $this->keys($visible));
    }

    /**
     * @return iterable<string, array{string|list<string>, list<string>}>
     */
    public static function requestedColumnsProvider(): iterable
    {
        yield 'unknown and repeated keys are dropped' => ['reason,unknown,reason', ['start', 'reason']];
        yield 'an array is no valid column list' => [['reason'], ['start']];
    }

    public function testResolvedColumnStateCanBeProvidedWithoutQueryParameters(): void
    {
        $table = $this->table(Request::create('/statistics/closures'));
        $table->columnVisibilityEnabled = true;
        $table->columnOrderingEnabled = true;
        $table->visibleColumnKeys = ['reason'];
        $table->columnOrder = ['reason', 'start', 'hospital'];
        $table->columns = [
            ['key' => 'start', 'label' => 'Start', 'required' => true],
            ['key' => 'hospital', 'label' => 'Hospital', 'configurable' => true],
            ['key' => 'reason', 'label' => 'Reason', 'configurable' => true, 'visible' => false],
        ];

        $visible = $table->getVisibleColumns();

        self::assertSame(['reason', 'start'], $this->keys($visible));
    }

    // Column ordering

    public function testColumnOrderIsIgnoredUntilOrderingIsEnabled(): void
    {
        $table = $this->orderedClosureTable(columnOrderingEnabled: false);

        $visible = $table->getVisibleColumns();

        self::assertSame(['start', 'hospital', 'reason'], $this->keys($visible), 'Existing tables ignore columnOrder until ordering is enabled.');
    }

    public function testEnabledColumnOrderingOrdersTheVisibleColumns(): void
    {
        $table = $this->orderedClosureTable(columnOrderingEnabled: true);

        $visible = $table->getVisibleColumns();

        self::assertSame(['reason', 'start', 'hospital'], $this->keys($visible));
    }

    public function testColumnChoicesFollowTheColumnOrderAndKeepHiddenPositions(): void
    {
        $table = $this->orderedClosureTable(columnOrderingEnabled: true);

        $choices = $table->getColumnVisibilityChoices();

        self::assertSame(['reason', 'start', 'hospital', 'duration'], array_map(
            static fn (array $choice): string => $choice['column']->key,
            $choices,
        ));
    }

    public function testMoveDownUrlKeepsTheTableStateExceptThePage(): void
    {
        $table = $this->orderedClosureTable(columnOrderingEnabled: true);

        $moveDownUrl = $table->getColumnVisibilityChoices()[0]['moveDownUrl'];

        self::assertStringContainsString('columnOrder=start%2Creason%2Chospital%2Cduration', $moveDownUrl);
        self::assertStringContainsString('scope=public', $moveDownUrl);
        self::assertStringContainsString('sortBy=startsAt', $moveDownUrl);
        self::assertStringContainsString('orderBy=desc', $moveDownUrl);
        self::assertStringContainsString('limit=50', $moveDownUrl);
        self::assertStringNotContainsString('page=', $moveDownUrl);
    }

    public function testFixedColumnsKeepTheirSlotWhenTheOrderChanges(): void
    {
        $table = $this->fixedColumnsTable();

        $visible = $table->getVisibleColumns();

        self::assertSame(['icon', 'beds', 'name', 'tier', 'actions'], $this->keys($visible));
    }

    public function testFixedColumnsAreNoColumnChoices(): void
    {
        $table = $this->fixedColumnsTable();

        $choices = $table->getColumnVisibilityChoices();

        self::assertSame(['beds', 'name', 'tier'], array_map(
            static fn (array $choice): string => $choice['column']->key,
            $choices,
        ));
    }

    // Sort menu and reset links

    public function testSortMenuIsHiddenWithoutColumnVisibility(): void
    {
        $table = $this->presentationTable(columnVisibilityEnabled: false);

        $shown = $table->getShouldShowSortMenu();

        self::assertFalse($shown);
    }

    public function testSortMenuIsShownWithColumnVisibility(): void
    {
        $table = $this->presentationTable();

        $shown = $table->getShouldShowSortMenu();

        self::assertTrue($shown);
    }

    public function testSortChoicesListTheSortableColumnsAndMarkTheCurrentSort(): void
    {
        $table = $this->presentationTable();

        $choices = $table->getSortChoices();

        self::assertSame(['start', 'hospital', 'reason'], array_column($choices, 'sortKey'));
        self::assertFalse($choices[0]['selected']);
        self::assertTrue($choices[1]['selected']);
    }

    public function testSelectedSortDirectionIsTheCurrentOrder(): void
    {
        $table = $this->presentationTable();

        $direction = $table->getSelectedSortDirection();

        self::assertSame('asc', $direction);
    }

    public function testOffersThreePageSizes(): void
    {
        $table = $this->presentationTable();

        $sizes = $table->getPageSizes();

        self::assertSame([25, 50, 100], $sizes);
    }

    public function testSortFormHiddenFieldsKeepTheFiltersButNotSortLimitOrPage(): void
    {
        $table = $this->presentationTable();

        $hidden = array_column($table->getSortFormHiddenFields(), 'value', 'name');

        self::assertSame('public', $hidden['scope']);
        self::assertSame('hospital', $hidden['columns']);
        self::assertSame('technical_fault', $hidden['closureReasons[0]']);
        self::assertArrayNotHasKey('sortBy', $hidden);
        self::assertArrayNotHasKey('limit', $hidden);
        self::assertArrayNotHasKey('page', $hidden);
    }

    public function testSortFormActionIsTheTableRoute(): void
    {
        $table = $this->presentationTable();

        $action = $table->getSortFormAction();

        self::assertSame('/explore/state', $action);
    }

    public function testSortResetUrlDropsSortLimitAndPage(): void
    {
        $table = $this->presentationTable();

        $url = $table->sortResetUrl();

        self::assertStringContainsString('scope=public', $url);
        self::assertStringContainsString('columns=hospital', $url);
        self::assertStringNotContainsString('sortBy=', $url);
        self::assertStringNotContainsString('orderBy=', $url);
        self::assertStringNotContainsString('limit=', $url);
        self::assertStringNotContainsString('page=', $url);
    }

    public function testColumnResetUrlDropsColumnsColumnOrderAndPage(): void
    {
        $table = $this->presentationTable();

        $url = $table->columnResetUrl();

        self::assertStringContainsString('scope=public', $url);
        self::assertStringContainsString('sortBy=hospital', $url);
        self::assertStringContainsString('limit=50', $url);
        self::assertStringNotContainsString('columns=', $url);
        self::assertStringNotContainsString('columnOrder=', $url);
        self::assertStringNotContainsString('page=', $url);
    }

    // Own cursor paginator

    public function testDetectsTheCursorPaginator(): void
    {
        $table = $this->cursorTable();

        $isCursor = $table->isCursorPaginator();

        self::assertTrue($isCursor);
    }

    public function testTheCursorPaginatorIsNoUxPaginator(): void
    {
        $table = $this->cursorTable();

        $isUx = $table->isUxPaginator();

        self::assertFalse($isUx);
    }

    public function testShowsTheFooterForACursorPageWithRows(): void
    {
        $table = $this->cursorTable();

        $shown = $table->getShouldShowFooter();

        self::assertTrue($shown);
    }

    public function testHidesTheFooterForAnEmptyCursorPage(): void
    {
        $table = $this->cursorTable(new CursorPaginator([], 25, null));

        $shown = $table->getShouldShowFooter();

        self::assertFalse($shown);
    }

    public function testCursorPreviousUrlUsesThePreviousCursor(): void
    {
        $table = $this->cursorTable();

        $url = (string) $table->cursorPreviousUrl();

        self::assertStringContainsString('cursor=prev-cursor', $url);
    }

    public function testCursorNextUrlUsesTheNextCursor(): void
    {
        $table = $this->cursorTable();

        $url = (string) $table->cursorNextUrl();

        self::assertStringContainsString('cursor=next-cursor', $url);
    }

    public function testTheFirstCursorPageHasNoPreviousLinkEvenWithACursorInTheUrl(): void
    {
        $table = $this->cursorTable(new CursorPaginator([['publicId' => '1']], 25, 'next-cursor'));

        $url = $table->cursorPreviousUrl();

        self::assertNull($url, 'The first page has no previous link, even with a cursor in the URL.');
    }

    public function testCursorNextUrlNeedsANonEmptyCursor(): void
    {
        $table = $this->table(Request::create('/explore/allocation'));
        $table->paginationRoute = 'app_explore_allocation_list';
        $table->paginator = new CursorPaginator([['name' => 'Kiel']], 25, '');

        $url = $table->cursorNextUrl();

        self::assertNull($url);
    }

    public function testCursorNextUrlNeedsAPaginator(): void
    {
        $table = $this->table(Request::create('/explore/allocation'));
        $table->paginationRoute = 'app_explore_allocation_list';

        $url = $table->cursorNextUrl();

        self::assertNull($url);
    }

    public function testAnEmptyCursorInTheRequestGivesNoPreviousUrl(): void
    {
        $table = $this->table(Request::create('/explore/allocation', 'GET', ['cursor' => '']));
        $table->paginationRoute = 'app_explore_allocation_list';

        $url = $table->cursorPreviousUrl();

        self::assertNull($url);
    }

    public function testWithoutRequestThereIsNoPreviousCursorUrl(): void
    {
        $table = $this->tableWithoutRequest();

        $url = $table->cursorPreviousUrl();

        self::assertNull($url);
    }

    // UX offset paginator

    public function testDetectsTheUxPaginator(): void
    {
        $table = $this->uxTable();

        $isUx = $table->isUxPaginator();

        self::assertTrue($isUx);
    }

    public function testTheUxPaginatorIsNoCursorPaginator(): void
    {
        $table = $this->uxTable();

        $isCursor = $table->isCursorPaginator();

        self::assertFalse($isCursor);
    }

    public function testShowsTheFooterForAUxPageWithRows(): void
    {
        $table = $this->uxTable();

        $shown = $table->getShouldShowFooter();

        self::assertTrue($shown);
    }

    public function testTheUxPaginatorSuppliesThePageSize(): void
    {
        $table = $this->uxTable();

        $pageSize = $table->getPageSize();

        self::assertSame(25, $pageSize);
    }

    public function testTheUxPaginatorSuppliesTheRowsOfThePage(): void
    {
        $table = $this->uxTable();

        $rows = $table->getRowItems();

        self::assertCount(5, $rows, '30 rows, 25 per page: page 2 holds rows 26 to 30.');
        self::assertIsArray($rows[0]);
        self::assertSame('Row 26', $rows[0]['name']);
    }

    public function testUxPageSizeLinksKeepTheQueryAndStartAtTheFirstPage(): void
    {
        $table = $this->uxTable();

        $link = $table->getPageSizeLinks()[0];

        self::assertTrue($link['active']);
        self::assertStringContainsString('limit=25', $link['url']);
        self::assertStringContainsString('page=1', $link['url']);
        self::assertStringContainsString('search=alpha', $link['url']);
    }

    // Native UX cursor paginator

    public function testANativeUxCursorPaginatorCountsAsCursorPaginator(): void
    {
        $table = $this->nativeCursorTable($this->nativeCursorPage(null));

        $isCursor = $table->isCursorPaginator();

        self::assertTrue($isCursor);
    }

    public function testANativeUxCursorPaginatorIsNoUxOffsetPaginator(): void
    {
        $table = $this->nativeCursorTable($this->nativeCursorPage(null));

        $isUx = $table->isUxPaginator();

        self::assertFalse($isUx);
    }

    public function testTheNativeUxCursorPaginatorSuppliesThePageSize(): void
    {
        $table = $this->nativeCursorTable($this->nativeCursorPage(null));

        $pageSize = $table->getPageSize();

        self::assertSame(2, $pageSize);
    }

    public function testTheNativeUxCursorPaginatorSuppliesTheRowsOfThePage(): void
    {
        $table = $this->nativeCursorTable($this->nativeCursorPage(null));

        $rows = $table->getRowItems();

        self::assertCount(2, $rows);
    }

    public function testTheFirstNativeCursorPageHasNoPreviousUrl(): void
    {
        $table = $this->nativeCursorTable($this->nativeCursorPage(null));

        $url = $table->cursorPreviousUrl();

        self::assertNull($url);
    }

    public function testTheNativeCursorNextUrlKeepsTheTableQuery(): void
    {
        $firstPage = $this->nativeCursorPage(null);
        $table = $this->nativeCursorTable($firstPage);

        $url = (string) $table->cursorNextUrl();

        self::assertStringContainsString('cursor='.urlencode((string) $firstPage->getNextCursor()), $url);
        self::assertStringContainsString('limit=2', $url, 'Cursor links keep the table query.');
        self::assertStringContainsString('sortBy=age', $url);
    }

    public function testTheSecondNativeCursorPageHasAPreviousUrl(): void
    {
        $secondPage = $this->nativeCursorPage($this->nativeCursorPage(null)->getNextCursor());
        $table = $this->nativeCursorTable($secondPage);

        $url = (string) $table->cursorPreviousUrl();

        self::assertStringContainsString('cursor='.urlencode((string) $secondPage->getPreviousCursor()), $url);
    }

    public function testChangingThePageSizeOfACursorTableStartsOver(): void
    {
        $table = $this->nativeCursorTable($this->nativeCursorPage($this->nativeCursorPage(null)->getNextCursor()));

        $limitLink = $table->getPageSizeLinks()[0]['url'];

        self::assertStringNotContainsString('cursor=', $limitLink, 'Changing the page size starts over.');
    }

    // Rows

    public function testWithoutRowsOrPaginatorThereAreNoRowItems(): void
    {
        $table = $this->table(Request::create('/explore/state'));

        $rows = $table->getRowItems();

        self::assertSame([], $rows);
    }

    public function testGivenRowsAreTheRowItems(): void
    {
        $table = $this->table(Request::create('/explore/state'));
        $table->rows = [['name' => 'Kiel']];

        $rows = $table->getRowItems();

        self::assertSame([['name' => 'Kiel']], $rows);
    }

    public function testRowsFromAnIteratorBecomeAList(): void
    {
        $table = $this->table(Request::create('/explore/state'));
        $table->rows = new \ArrayIterator(['kiel' => ['name' => 'Kiel'], 'mainz' => ['name' => 'Mainz']]);

        $rows = $table->getRowItems();

        self::assertSame([['name' => 'Kiel'], ['name' => 'Mainz']], $rows);
    }

    public function testATableWithoutColumnsIsNotDeclarative(): void
    {
        $table = $this->table(Request::create('/explore/state'));

        $declarative = $table->isDeclarative();

        self::assertFalse($declarative);
    }

    public function testATableWithColumnsIsDeclarative(): void
    {
        $table = $this->cellTable();

        $declarative = $table->isDeclarative();

        self::assertTrue($declarative);
    }

    // Cells

    public function testCellValueReadsTheColumnKey(): void
    {
        $table = $this->cellTable();

        $value = $table->cellValue(['name' => 'Kiel'], $this->linkColumn());

        self::assertSame('Kiel', $value);
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $column
     */
    #[DataProvider('cellHrefProvider')]
    public function testCellHrefFillsTheRouteParametersFromTheRow(array $row, array $column, ?string $expectedHref): void
    {
        $table = $this->cellTable();

        $href = $table->cellHref($row, DataTableColumn::fromArray($column));

        self::assertSame($expectedHref, $href);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, mixed>, ?string}>
     */
    public static function cellHrefProvider(): iterable
    {
        $link = ['key' => 'name', 'route' => 'app_explore_hospital_show', 'routeParams' => ['publicId' => 'publicId']];

        yield 'parameter from the row' => [['publicId' => 'abc'], $link, '/explore/state?publicId=abc'];
        yield 'empty parameter value gives no link' => [['publicId' => ''], $link, null];
        yield 'column without route gives no link' => [['name' => 'Kiel'], ['key' => 'name'], null];
        yield 'invalid routeParams are ignored' => [['publicId' => 'abc'], ['key' => 'name', 'route' => 'app_explore_hospital_show', 'routeParams' => 'invalid'], '/explore/state'];
        yield 'a numeric parameter name is ignored' => [['publicId' => 'abc'], ['key' => 'name', 'route' => 'app_explore_hospital_show', 'routeParams' => [1 => 'publicId']], '/explore/state'];
        yield 'a non-string property is ignored' => [['publicId' => 'abc'], ['key' => 'name', 'route' => 'app_explore_hospital_show', 'routeParams' => ['publicId' => 1]], '/explore/state'];
    }

    /**
     * @param array<string, mixed> $column
     */
    #[DataProvider('badgeNumberProvider')]
    public function testBadgeNumberReadsTheNumberProperty(array $column, ?int $expectedNumber): void
    {
        $table = $this->cellTable();

        $number = $table->badgeNumber(['beds' => 12], DataTableColumn::fromArray($column));

        self::assertSame($expectedNumber, $number);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, ?int}>
     */
    public static function badgeNumberProvider(): iterable
    {
        yield 'with number property' => [['key' => 'size', 'numberProperty' => 'beds'], 12];
        yield 'without number property' => [['key' => 'size'], null];
    }

    public function testBadgeViewTranslatesTheValueOfAKnownPalette(): void
    {
        $table = $this->cellTable();

        $view = $table->badgeView(['location' => 'Urban'], DataTableColumn::fromArray(['key' => 'location', 'badgePalette' => 'hospital_location']));

        self::assertEquals(new TranslatableMessage('hospital.badge.location.Urban', domain: 'allocation'), $view->label);
    }

    public function testBadgeViewWithAnInvalidPaletteHasAnEmptyLabel(): void
    {
        $table = $this->cellTable();

        $view = $table->badgeView(['location' => false], DataTableColumn::fromArray(['key' => 'location', 'badgePalette' => 12]));

        self::assertSame('', $view->label);
    }

    /**
     * @param array<string, bool> $row
     */
    #[DataProvider('rowClassProvider')]
    public function testRowCssClassFollowsTheRowClassProperty(?string $rowClassProperty, ?string $rowClass, array $row, string $expectedClass): void
    {
        $table = $this->table(Request::create('/explore/hospital'));
        $table->rowClassProperty = $rowClassProperty;
        $table->rowClass = $rowClass;

        $class = $table->rowCssClass($row);

        self::assertSame($expectedClass, $class);
    }

    /**
     * @return iterable<string, array{?string, ?string, array<string, bool>, string}>
     */
    public static function rowClassProvider(): iterable
    {
        yield 'property set' => ['closed', 'is-closed', ['closed' => true], 'is-closed'];
        yield 'property not set' => ['closed', 'is-closed', ['closed' => false], ''];
        yield 'no row class configured' => [null, null, ['closed' => true], ''];
    }

    public function testIsSortedByTheCurrentSortKey(): void
    {
        $table = $this->cellTable();

        $sorted = $table->isSortedBy(DataTableColumn::fromArray(['key' => 'name']));

        self::assertTrue($sorted);
    }

    // Mobile layout and breakpoint

    public function testMobileLayoutDefaultsToScroll(): void
    {
        $table = $this->table(Request::create('/import'));
        $table->columns = [['key' => 'name', 'label' => 'Name']];

        $layout = $table->getMobileLayoutMode();

        self::assertSame(DataTableMobileLayout::Scroll, $layout);
    }

    public function testAScrollTableHasNoMobileCards(): void
    {
        $table = $this->table(Request::create('/import'));
        $table->columns = [['key' => 'name', 'label' => 'Name']];

        $cards = $table->isMobileCards();

        self::assertFalse($cards);
    }

    public function testAnUnknownMobileLayoutIsRejected(): void
    {
        $table = $this->table(Request::create('/import'));
        $table->columns = [['key' => 'name', 'label' => 'Name']];
        $table->mobileLayout = 'stack';

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('Unknown DataTable mobileLayout "stack"; use one of: scroll, cards.');

        $table->getMobileLayoutMode();
    }

    public function testMobileBreakpointDefaultsToMd(): void
    {
        $table = $this->table(Request::create('/import'));

        $breakpoint = $table->getMobileBreakpointMode();

        self::assertSame(DataTableMobileBreakpoint::Md, $breakpoint);
    }

    public function testMobileBreakpointCanBeSet(): void
    {
        $table = $this->table(Request::create('/import'));
        $table->mobileBreakpoint = 'lg';

        $breakpoint = $table->getMobileBreakpointMode();

        self::assertSame(DataTableMobileBreakpoint::Lg, $breakpoint);
    }

    public function testAnUnknownMobileBreakpointIsRejected(): void
    {
        $table = $this->table(Request::create('/import'));
        $table->mobileBreakpoint = '900px';

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('Unknown DataTable mobileBreakpoint "900px"; use one of: sm, md, lg.');

        $table->getMobileBreakpointMode();
    }

    // Mobile cards

    public function testMobileCardsNeedDeclarativeColumns(): void
    {
        $table = $this->table(Request::create('/import'));
        $table->mobileLayout = 'cards';

        $cards = $table->isMobileCards();

        self::assertFalse($cards, 'The content escape hatch renders its own table.');
    }

    public function testMobileCardsWithColumnsAreShown(): void
    {
        $table = $this->mobileCardsTable([['key' => 'name', 'label' => 'Name', 'sortable' => true], ['key' => 'status', 'label' => 'Status']]);

        $cards = $table->isMobileCards();

        self::assertTrue($cards);
    }

    public function testMobileCardsShowTheSortMenu(): void
    {
        $table = $this->mobileCardsTable([['key' => 'name', 'label' => 'Name', 'sortable' => true], ['key' => 'status', 'label' => 'Status']]);

        $shown = $table->getShouldShowSortMenu();

        self::assertTrue($shown, 'Cards hide the sortable headers, so the menu takes over.');
    }

    public function testMobileCardsWithoutSortableColumnsShowNoSortMenu(): void
    {
        $table = $this->mobileCardsTable([['key' => 'status', 'label' => 'Status']]);

        $shown = $table->getShouldShowSortMenu();

        self::assertFalse($shown, 'Nothing to sort, no menu.');
    }

    #[DataProvider('mobilePrimaryProvider')]
    public function testOnlyTheConfiguredColumnIsTheCardTitle(string $layout, string $key, bool $expectedPrimary): void
    {
        $table = $this->mobileLabelTable($layout);

        $primary = $table->isMobilePrimary($this->column($table, $key));

        self::assertSame($expectedPrimary, $primary);
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function mobilePrimaryProvider(): iterable
    {
        yield 'scroll tables have no card title' => ['scroll', 'name', false];
        yield 'cards: the primary column' => ['cards', 'name', true];
        yield 'cards: another column' => ['cards', 'status', false];
    }

    #[DataProvider('mobileLabelProvider')]
    public function testMobileLabelsSkipTheTitleActionsAndUnlabelledColumns(string $layout, string $key, bool $expectedLabel): void
    {
        $table = $this->mobileLabelTable($layout);

        $hasLabel = $table->hasMobileLabel($this->column($table, $key));

        self::assertSame($expectedLabel, $hasLabel);
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function mobileLabelProvider(): iterable
    {
        yield 'scroll tables have no card labels' => ['scroll', 'status', false];
        yield 'cards: the title' => ['cards', 'name', false];
        yield 'cards: a labelled column' => ['cards', 'status', true];
        yield 'cards: an unlabelled column' => ['cards', 'participating', false];
        yield 'cards: the actions' => ['cards', 'actions', false];
    }

    public function testAMobileLabelOverrideGivesAnUnlabelledColumnALabel(): void
    {
        $table = $this->mobileActionTable('cards');

        $hasLabel = $table->hasMobileLabel($this->column($table, 'participating'));

        self::assertTrue($hasLabel);
    }

    #[DataProvider('mobileLabelTextProvider')]
    public function testMobileLabelTextPrefersTheOverride(string $key, string $expectedText): void
    {
        $table = $this->mobileActionTable('cards');

        $text = $table->mobileLabelText($this->column($table, $key));

        self::assertSame($expectedText, $text);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function mobileLabelTextProvider(): iterable
    {
        yield 'override' => ['participating', 'label.is_participating'];
        yield 'column label' => ['name', 'Name'];
    }

    #[DataProvider('mobileActionProvider')]
    public function testActionColumnsAndMarkedColumnsAreMobileActions(string $key, bool $expectedAction): void
    {
        $table = $this->mobileActionTable('cards');

        $action = $table->isMobileAction($this->column($table, $key));

        self::assertSame($expectedAction, $action);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function mobileActionProvider(): iterable
    {
        yield 'plain column' => ['name', false];
        yield 'actions column' => ['show', true];
        yield 'column marked as mobile action' => ['review', true];
    }

    public function testAMobileActionHasNoLabelledField(): void
    {
        $table = $this->mobileActionTable('cards');

        $hasLabel = $table->hasMobileLabel($this->column($table, 'review'));

        self::assertFalse($hasLabel, 'Action columns go into the menu, not into a labelled field.');
    }

    public function testListsTheMobileActionColumns(): void
    {
        $table = $this->mobileActionTable('cards');

        $columns = $table->getMobileActionColumns();

        self::assertSame(['show', 'review'], $this->keys($columns));
    }

    #[DataProvider('mobileActionMenuProvider')]
    public function testOnlyActionsColumnsAreActionMenus(string $key, bool $expectedMenu): void
    {
        $table = $this->mobileActionTable('cards');

        $menu = $table->isMobileActionMenu($this->column($table, $key));

        self::assertSame($expectedMenu, $menu);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function mobileActionMenuProvider(): iterable
    {
        yield 'actions column' => ['show', true];
        yield 'column marked as mobile action' => ['review', false];
    }

    public function testScrollTablesKeepTheirInlineActions(): void
    {
        $table = $this->mobileActionTable('scroll');

        $columns = $table->getMobileActionColumns();

        self::assertSame([], $columns, 'Tables keep their inline actions.');
    }

    // Mobile card title

    #[DataProvider('mobileOrderProvider')]
    public function testMobileOrderMovesListedColumnsFirstInCards(string $layout, string $key, ?int $expectedOrder): void
    {
        $table = $this->mobileTitleTable($layout);

        $order = $table->mobileOrder($this->column($table, $key));

        self::assertSame($expectedOrder, $order);
    }

    /**
     * @return iterable<string, array{string, string, ?int}>
     */
    public static function mobileOrderProvider(): iterable
    {
        yield 'scroll tables set no card order' => ['scroll', 'times', null];
        yield 'cards: listed column' => ['cards', 'times', -1];
        yield 'cards: title part' => ['cards', 'urgency', null];
    }

    #[DataProvider('mobileTitleLabelProvider')]
    public function testTitlePartsAndDisabledLabelsHaveNoMobileLabel(string $key): void
    {
        $table = $this->mobileTitleTable('cards');

        $hasLabel = $table->hasMobileLabel($this->column($table, $key));

        self::assertFalse($hasLabel);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function mobileTitleLabelProvider(): iterable
    {
        yield 'mobileLabel false drops the label' => ['times'];
        yield 'title part' => ['urgency'];
    }

    #[DataProvider('mobileTitlePartProvider')]
    public function testOnlyListedColumnsAreTitleParts(string $key, bool $expectedPart): void
    {
        $table = $this->mobileTitleTable('cards');

        $part = $table->isMobileTitlePart($this->column($table, $key));

        self::assertSame($expectedPart, $part);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function mobileTitlePartProvider(): iterable
    {
        yield 'listed column' => ['urgency', true];
        yield 'the title itself is not a title part' => ['indication', false];
    }

    public function testATitlePartSitsInTheSecondTitleRow(): void
    {
        $table = $this->mobileTitleTable('cards');

        $row = $table->mobileTitleRow($this->column($table, 'urgency'));

        self::assertSame(2, $row);
    }

    public function testScrollTablesHaveNoDirectAction(): void
    {
        $table = $this->mobileTitleTable('scroll');

        $direct = $table->isMobileDirectAction();

        self::assertFalse($direct);
    }

    public function testASingleDetailActionIsShownAsLink(): void
    {
        $table = $this->mobileTitleTable('cards');

        $direct = $table->isMobileDirectAction();

        self::assertTrue($direct, 'A single detail action is shown as a link.');
    }

    public function testSeveralActionsKeepTheMenu(): void
    {
        $table = $this->mobileTitleTable('cards', [['key' => 'review', 'label' => 'Review', 'type' => 'custom', 'mobileAction' => true]]);

        $direct = $table->isMobileDirectAction();

        self::assertFalse($direct, 'Several actions keep the menu.');
    }

    private function table(Request $request): DataTable
    {
        return new DataTable(new RequestStack([$request]), new FixedPathUrlGenerator(), new DataTableValueResolver(), new BadgePalette());
    }

    private function tableWithoutRequest(): DataTable
    {
        $table = new DataTable(new RequestStack(), new FixedPathUrlGenerator(), new DataTableValueResolver(), new BadgePalette());
        $table->columns = [['key' => 'name', 'label' => 'Name', 'sortable' => true]];

        return $table;
    }

    private function sortableNameColumn(): DataTableColumn
    {
        return DataTableColumn::fromArray(['key' => 'name', 'label' => 'Name', 'sortable' => true]);
    }

    private function closureColumnsTable(bool $columnVisibilityEnabled): DataTable
    {
        $table = $this->table(Request::create('/statistics/closures', 'GET', ['scope' => 'hospital', 'period' => 'month', 'page' => '3']));
        $table->paginationRoute = 'app_stats_closure_analytics_details';
        $table->columnVisibilityEnabled = $columnVisibilityEnabled;
        $table->columns = [
            ['key' => 'start', 'label' => 'Start', 'required' => true],
            ['key' => 'hospital', 'label' => 'Hospital', 'configurable' => true],
            ['key' => 'reason', 'label' => 'Reason', 'configurable' => true, 'visible' => false],
            ['key' => 'internal', 'label' => 'Internal', 'visible' => false],
        ];

        return $table;
    }

    private function orderedClosureTable(bool $columnOrderingEnabled): DataTable
    {
        $table = $this->table(Request::create('/statistics/closures', 'GET', [
            'columns' => 'hospital,reason',
            'columnOrder' => 'reason,start,hospital,unknown,duration',
            'scope' => 'public',
            'sortBy' => 'startsAt',
            'orderBy' => 'desc',
            'limit' => '50',
            'page' => '2',
        ]));
        $table->paginationRoute = 'app_stats_closure_analytics_details';
        $table->columnVisibilityEnabled = true;
        $table->columnOrderingEnabled = $columnOrderingEnabled;
        $table->columns = [
            ['key' => 'start', 'label' => 'Start', 'required' => true],
            ['key' => 'hospital', 'label' => 'Hospital', 'configurable' => true],
            ['key' => 'duration', 'label' => 'Duration', 'configurable' => true, 'visible' => false],
            ['key' => 'reason', 'label' => 'Reason', 'configurable' => true, 'visible' => false],
        ];

        return $table;
    }

    private function fixedColumnsTable(): DataTable
    {
        $table = $this->table(Request::create('/explore/hospital'));
        $table->columnVisibilityEnabled = true;
        $table->columnOrderingEnabled = true;
        // A saved order only knows the picker columns; the fixed icon column is appended by the service.
        $table->columnOrder = ['beds', 'name', 'tier', 'icon'];
        $table->columns = [
            ['key' => 'icon', 'label' => ''],
            ['key' => 'name', 'label' => 'Name', 'required' => true],
            ['key' => 'tier', 'label' => 'Tier', 'configurable' => true],
            ['key' => 'beds', 'label' => 'Beds', 'configurable' => true],
            ['key' => 'actions', 'label' => ''],
        ];

        return $table;
    }

    private function presentationTable(bool $columnVisibilityEnabled = true): DataTable
    {
        $table = $this->table(Request::create('/statistics/closures', 'GET', [
            'scope' => 'public',
            'columns' => 'hospital',
            'columnOrder' => 'hospital,start',
            'sortBy' => 'hospital',
            'orderBy' => 'asc',
            'limit' => '50',
            'page' => '2',
            'closureReasons' => ['technical_fault'],
        ]));
        $table->paginationRoute = 'app_stats_closure_analytics_details';
        $table->sortBy = 'hospital';
        $table->orderBy = 'asc';
        $table->columnVisibilityEnabled = $columnVisibilityEnabled;
        $table->columns = [
            ['key' => 'start', 'label' => 'Start', 'sortable' => true, 'required' => true],
            ['key' => 'hospital', 'label' => 'Hospital', 'sortable' => true, 'configurable' => true],
            ['key' => 'reason', 'label' => 'Reason', 'sortable' => true, 'configurable' => true, 'visible' => false],
        ];

        return $table;
    }

    private function cursorTable(?CursorPaginator $paginator = null): DataTable
    {
        $table = $this->table(Request::create('/explore/allocation', 'GET', ['cursor' => 'abc']));
        $table->paginationRoute = 'app_explore_allocation_list';
        $table->paginator = $paginator ?? new CursorPaginator([['publicId' => '1']], 25, 'next-cursor', 'prev-cursor', ResultCount::exact(1200));
        $table->columns = [DataTableColumn::fromArray(['key' => 'name', 'label' => 'Name'])];

        return $table;
    }

    private function uxTable(): DataTable
    {
        $rows = array_map(static fn (int $i): array => ['name' => 'Row '.$i], range(1, 30));
        $table = $this->table(Request::create('/explore/infection', 'GET', ['page' => '2', 'search' => 'alpha']));
        $table->paginationRoute = 'app_explore_infection_list';
        $table->paginator = PaginatorFactory::create()->query($rows)->perPage(25)->paginate(page: 2);

        return $table;
    }

    /**
     * @return CursorPagination<mixed>
     */
    private function nativeCursorPage(?string $cursor): CursorPagination
    {
        $rows = array_map(static fn (int $i): array => ['id' => $i, 'name' => 'Row '.$i], range(1, 5));

        return PaginatorFactory::create()
            ->cursor($rows)
            ->orderBy('id', 'ASC')
            ->context('data-table-test')
            ->perPage(2)
            ->cursor($cursor)
            ->paginate();
    }

    /**
     * @param CursorPagination<mixed> $page
     */
    private function nativeCursorTable(CursorPagination $page): DataTable
    {
        $table = $this->table(Request::create('/explore/allocation', 'GET', ['limit' => '2', 'sortBy' => 'age']));
        $table->paginationRoute = 'app_explore_allocation_list';
        $table->paginator = $page;

        return $table;
    }

    private function cellTable(): DataTable
    {
        $table = $this->table(Request::create('/explore/hospital'));
        $table->paginationRoute = 'app_explore_hospital_show';
        $table->sortBy = 'name';
        $table->columns = [['key' => 'name', 'label' => 'Name', 'sortable' => true]];

        return $table;
    }

    private function linkColumn(): DataTableColumn
    {
        return DataTableColumn::fromArray(['key' => 'name', 'route' => 'app_explore_hospital_show', 'routeParams' => ['publicId' => 'publicId']]);
    }

    /**
     * @param list<array<string, mixed>> $columns
     */
    private function mobileCardsTable(array $columns): DataTable
    {
        $table = $this->table(Request::create('/import'));
        $table->mobileLayout = 'cards';
        $table->columns = $columns;

        return $table;
    }

    private function mobileLabelTable(string $layout): DataTable
    {
        $table = $this->table(Request::create('/import'));
        $table->mobileLayout = $layout;
        $table->columns = [
            ['key' => 'name', 'label' => 'Name'],
            ['key' => 'status', 'label' => 'Status'],
            ['key' => 'participating', 'label' => '', 'type' => 'boolean'],
            ['key' => 'actions', 'label' => 'Actions', 'type' => 'actions'],
        ];
        $table->mobilePrimaryColumn = 'name';

        return $table;
    }

    private function mobileActionTable(string $layout): DataTable
    {
        $table = $this->table(Request::create('/explore/hospital'));
        $table->mobileLayout = $layout;
        $table->columns = [
            ['key' => 'participating', 'label' => '', 'type' => 'boolean', 'mobileLabel' => 'label.is_participating'],
            ['key' => 'name', 'label' => 'Name'],
            ['key' => 'show', 'label' => '', 'type' => 'actions'],
            ['key' => 'review', 'label' => 'Review', 'type' => 'custom', 'mobileAction' => true],
        ];

        return $table;
    }

    /**
     * @param list<array<string, mixed>> $extraColumns
     */
    private function mobileTitleTable(string $layout, array $extraColumns = []): DataTable
    {
        $table = $this->table(Request::create('/explore/allocation'));
        $table->mobileLayout = $layout;
        $table->columns = [
            ['key' => 'times', 'label' => 'Times', 'mobileLabel' => false],
            ['key' => 'indication', 'label' => 'Indication'],
            ['key' => 'urgency', 'label' => 'Urgency'],
            ['key' => 'show', 'label' => '', 'type' => 'actions'],
            ...$extraColumns,
        ];
        $table->mobilePrimaryColumn = 'indication';
        $table->mobileTitleColumns = ['urgency'];
        $table->mobileColumnOrder = ['times'];

        return $table;
    }

    private function column(DataTable $table, string $key): DataTableColumn
    {
        foreach ($table->getVisibleColumns() as $column) {
            if ($key === $column->key) {
                return $column;
            }
        }

        self::fail(\sprintf('Column "%s" is not visible.', $key));
    }

    /**
     * @param list<DataTableColumn> $columns
     *
     * @return list<string>
     */
    private function keys(array $columns): array
    {
        return array_map(static fn (DataTableColumn $column): string => $column->key, $columns);
    }
}
