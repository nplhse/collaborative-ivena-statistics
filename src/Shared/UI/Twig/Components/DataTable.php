<?php

declare(strict_types=1);

namespace App\Shared\UI\Twig\Components;

use App\Shared\UI\Twig\DataTable\BadgePalette;
use App\Shared\UI\Twig\DataTable\BadgeView;
use App\Shared\UI\Twig\DataTable\DataTableBulkAction;
use App\Shared\UI\Twig\DataTable\DataTableColumn;
use App\Shared\UI\Twig\DataTable\DataTableColumnType;
use App\Shared\UI\Twig\DataTable\DataTableMobileBreakpoint;
use App\Shared\UI\Twig\DataTable\DataTableMobileLayout;
use App\Shared\UI\Twig\DataTable\DataTableRowAction;
use App\Shared\UI\Twig\DataTable\DataTableValueResolver;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\UX\Pagination\CursorPaginationInterface;
use Symfony\UX\Pagination\PaginationInterface;
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

#[AsTwigComponent(name: 'DataTable', template: '@Shared/components/DataTable.html.twig')]
final class DataTable
{
    /** @var list<string> */
    public const array DROP_QUERY_KEYS = ['page', 'cursor', 'after', 'before'];

    /** @var list<int> */
    public const array PAGE_SIZES = [25, 50, 100];

    public ?string $title = null;

    /** Level of the title: 2 directly below the page title, 3 inside a section, 4 below that (#2999). The look stays the same. */
    public int $headingLevel = 2;

    /**
     * Numbered or cursor pagination; the footer picks page numbers or previous/next
     * from the type (CursorPaginationInterface means previous/next).
     *
     * @var PaginationInterface<mixed>|null
     */
    public ?PaginationInterface $paginator = null;

    /** Query parameter that carries the cursor in previous/next links. */
    public string $cursorParam = 'cursor';

    public ?string $paginationRoute = null;

    public bool $showPaginationFooter = true;

    /**
     * @var list<array{path?: string, name?: string, active?: bool}>|null
     */
    public ?array $tabs = null;

    /**
     * @var iterable<mixed>|null
     */
    public mixed $rows = null;

    /**
     * @var list<DataTableColumn|array<string, mixed>>|null
     */
    public ?array $columns = null;

    public ?string $sortBy = null;

    public ?string $orderBy = null;

    public string $pageParam = 'page';

    public string $limitParam = 'limit';

    public string $sortByParam = 'sortBy';

    public string $orderByParam = 'orderBy';

    public bool $columnVisibilityEnabled = false;

    public string $columnVisibilityParam = 'columns';

    public bool $columnOrderingEnabled = false;

    public string $columnOrderParam = 'columnOrder';

    /** @var list<string>|null */
    public ?array $visibleColumnKeys = null;

    /** @var list<string>|null */
    public ?array $columnOrder = null;

    public ?string $preferenceKey = null;

    public ?string $preferenceSaveUrl = null;

    public ?string $preferenceCsrfToken = null;

    public ?string $preferenceReturnUrl = null;

    public bool $persistSort = false;

    public bool $loading = false;

    /**
     * The rows are withheld (for example a comparison with too few contributing hospitals, #1856): the card keeps its
     * title and shows placeholder rows; toolbar, bulk actions and pagination are not rendered.
     */
    public bool $withheld = false;

    public ?string $emptyTitle = null;

    public ?string $emptyDescription = null;

    public ?string $emptyIcon = null;

    public ?string $rowClassProperty = null;

    public ?string $rowClass = null;

    /**
     * Extends the title link of a row to the whole row (#3034). The cell template marks the link with the class
     * `data-table-title-link`; other links in the row keep their target.
     */
    public bool $rowLink = false;

    public ?string $rowTestId = null;

    /**
     * Extra variables passed into custom cell templates.
     *
     * @var array<string, mixed>
     */
    public array $cellContext = [];

    public ?string $turboFrame = null;

    /**
     * Layout below the md breakpoint: `scroll` (default) or `cards`. Cards only apply to declarative tables.
     *
     * @see DataTableMobileLayout
     */
    public string $mobileLayout = DataTableMobileLayout::Scroll->value;

    /** Column key shown as the card title in the cards layout; without it every field is a label/value pair. */
    public ?string $mobilePrimaryColumn = null;

    /**
     * Column keys shown inside the card title box, below the primary column and without a label.
     *
     * @var list<string>
     */
    public array $mobileTitleColumns = [];

    /**
     * Column keys that come first in a card, right below the title; the other fields keep the table order.
     *
     * @var list<string>
     */
    public array $mobileColumnOrder = [];

    /**
     * Table width below which the cards layout applies: `sm` (576 px), `md` (768 px, default) or `lg` (992 px).
     *
     * @see DataTableMobileBreakpoint
     */
    public string $mobileBreakpoint = DataTableMobileBreakpoint::Md->value;

    /**
     * Actions of a single row, shown in a fixed last column (#3034): at most one primary action as a button, the
     * others in the "more" menu. Arrays use the parameter names of DataTableRowAction as keys.
     *
     * @var list<DataTableRowAction|array{key: string, label: string, icon: string, route: string, routeParams?: array<string, string>, query?: array<string, mixed>, labelDomain?: string, primary?: bool, visibleProperty?: string|null}>
     */
    public array $rowActions = [];

    /** Row property with the name of the record; it completes the accessible names of the row actions. */
    public ?string $rowNameProperty = null;

    /**
     * Bulk actions for selected rows. Selection is enabled when actions, a form action and a CSRF token are set.
     *
     * @var list<DataTableBulkAction>
     */
    public array $bulkActions = [];

    public ?string $bulkFormAction = null;

    public ?string $bulkCsrfToken = null;

    /** Unique per page; also prefixes the confirmation dialog ids. */
    public string $bulkId = 'data-table-bulk';

    /** Row property holding the id that is posted as `ids[]`. */
    public string $bulkIdProperty = 'id';

    /** Row property that must be truthy for the row to get a checkbox; null selects every row. */
    public ?string $bulkSelectableProperty = null;

    /**
     * Ids of the rows that get a checkbox, for example those the user may change; null selects every row.
     *
     * @var list<int|string>|null
     */
    public ?array $bulkSelectableIds = null;

    public function __construct(
        private readonly RequestStack $requestStack,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly DataTableValueResolver $valueResolver,
        private readonly BadgePalette $badgePalette,
    ) {
    }

    public function isBulkEnabled(): bool
    {
        return !$this->withheld
            && [] !== $this->bulkActions
            && null !== $this->bulkFormAction
            && '' !== $this->bulkFormAction
            && null !== $this->bulkCsrfToken;
    }

    /**
     * @param object|array<string, mixed> $row
     */
    public function bulkRowId(object|array $row): ?string
    {
        $id = $this->valueResolver->scalar($this->valueResolver->read($row, $this->bulkIdProperty));

        return null === $id || '' === $id ? null : $id;
    }

    /**
     * @param object|array<string, mixed> $row
     */
    public function isBulkSelectable(object|array $row): bool
    {
        $id = $this->bulkRowId($row);
        if (null === $id) {
            return false;
        }

        if (null !== $this->bulkSelectableIds && !\in_array($id, array_map(strval(...), $this->bulkSelectableIds), true)) {
            return false;
        }

        return null === $this->bulkSelectableProperty || (bool) $this->valueResolver->read($row, $this->bulkSelectableProperty);
    }

    public function getColumnCount(): int
    {
        return \count($this->getVisibleColumns()) + ($this->isBulkEnabled() ? 1 : 0) + ([] === $this->rowActions ? 0 : 1);
    }

    public function isDeclarative(): bool
    {
        return [] !== $this->getVisibleColumns();
    }

    /**
     * @return list<DataTableColumn>
     */
    public function getVisibleColumns(): array
    {
        $visible = [];
        $selected = $this->visibleColumnKeys ?? $this->selectedColumnKeys();
        foreach ($this->orderedColumns() as $column) {
            if ($column->required
                || (!$column->configurable && $column->visible)
                || ($column->configurable && (null === $selected ? $column->visible : \in_array($column->key, $selected, true)))
            ) {
                $visible[] = $column;
            }
        }

        return $visible;
    }

    /**
     * @return list<array{column: DataTableColumn, visible: bool, url: string, moveUpUrl: string, moveDownUrl: string, canMoveUp: bool, canMoveDown: bool}>
     */
    public function getColumnVisibilityChoices(): array
    {
        if (!$this->columnVisibilityEnabled) {
            return [];
        }

        $visibleKeys = array_map(
            static fn (DataTableColumn $column): string => $column->key,
            $this->getVisibleColumns(),
        );
        $choices = [];
        $configurableColumns = array_values(array_filter(
            $this->orderedColumns(),
            static fn (DataTableColumn $column): bool => $column->configurable || $column->required,
        ));
        foreach ($configurableColumns as $index => $column) {
            if (!$column->configurable && !$column->required) {
                continue;
            }

            $choices[] = [
                'column' => $column,
                'visible' => \in_array($column->key, $visibleKeys, true),
                'url' => $column->required ? '#' : $this->columnVisibilityUrl($column),
                'moveUpUrl' => $this->columnMoveUrl($column, -1),
                'moveDownUrl' => $this->columnMoveUrl($column, 1),
                'canMoveUp' => $this->columnOrderingEnabled && $index > 0,
                'canMoveDown' => $this->columnOrderingEnabled && $index < \count($configurableColumns) - 1,
            ];
        }

        return $choices;
    }

    public function getShouldShowColumnVisibility(): bool
    {
        return [] !== $this->getColumnVisibilityChoices();
    }

    /**
     * Tables with bulk actions always show the header: the selection actions appear in it,
     * so the rows below do not move when the first row gets selected.
     */
    public function getShouldShowHeader(): bool
    {
        return (null !== $this->title && '' !== $this->title)
            || $this->getShouldShowHeaderActions()
            || $this->isBulkEnabled();
    }

    public function getShouldShowHeaderActions(): bool
    {
        return !$this->withheld
            && ($this->getShouldShowColumnVisibility() || $this->getShouldShowSortMenu());
    }

    /** Columns of the placeholder rows: the visible columns of a declarative table, otherwise four. */
    public function getWithheldColumnCount(): int
    {
        $visible = \count($this->getVisibleColumns());

        return $visible > 0 ? $visible : 4;
    }

    /**
     * The sort menu sits next to the column picker. Card tables always get it: their sortable
     * headers are visually hidden on narrow screens.
     */
    public function getShouldShowSortMenu(): bool
    {
        return ($this->columnVisibilityEnabled || $this->isMobileCards()) && [] !== $this->getSortChoices();
    }

    public function getMobileLayoutMode(): DataTableMobileLayout
    {
        return DataTableMobileLayout::tryFrom($this->mobileLayout)
            ?? throw new \InvalidArgumentException(\sprintf('Unknown DataTable mobileLayout "%s"; use one of: %s.', $this->mobileLayout, implode(', ', array_column(DataTableMobileLayout::cases(), 'value'))));
    }

    public function getMobileBreakpointMode(): DataTableMobileBreakpoint
    {
        return DataTableMobileBreakpoint::tryFrom($this->mobileBreakpoint)
            ?? throw new \InvalidArgumentException(\sprintf('Unknown DataTable mobileBreakpoint "%s"; use one of: %s.', $this->mobileBreakpoint, implode(', ', array_column(DataTableMobileBreakpoint::cases(), 'value'))));
    }

    /**
     * The `content` escape hatch renders its own table, so cards need declarative columns.
     */
    public function isMobileCards(): bool
    {
        return DataTableMobileLayout::Cards === $this->getMobileLayoutMode() && $this->isDeclarative();
    }

    public function isMobilePrimary(DataTableColumn $column): bool
    {
        return $this->isMobileCards() && null !== $this->mobilePrimaryColumn && $column->key === $this->mobilePrimaryColumn;
    }

    /**
     * Cards label every value except the title and row actions. Columns without a header label (an icon
     * column) can set `mobileLabel` to get a label in cards only; `mobileLabel: false` drops the label for
     * cells that label their parts themselves.
     */
    public function hasMobileLabel(DataTableColumn $column): bool
    {
        return $this->isMobileCards()
            && !$this->isMobilePrimary($column)
            && !$this->isMobileTitlePart($column)
            && !$this->isMobileAction($column)
            && false !== $column->option('mobileLabel')
            && '' !== $this->mobileLabelText($column);
    }

    /**
     * A column of `mobileTitleColumns` that joins the title box (the title itself is the primary column).
     */
    public function isMobileTitlePart(DataTableColumn $column): bool
    {
        return $this->isMobileCards()
            && !$this->isMobilePrimary($column)
            && \in_array($column->key, $this->mobileTitleColumns, true);
    }

    /**
     * Grid row of a title part: the title is row 1, the parts follow in the configured order.
     */
    public function mobileTitleRow(DataTableColumn $column): ?int
    {
        if (!$this->isMobileTitlePart($column)) {
            return null;
        }

        return (int) array_search($column->key, $this->mobileTitleColumns, true) + 2;
    }

    /**
     * A single `actions` column (a detail link) shows as a link in the card instead of the "more" menu.
     */
    public function isMobileDirectAction(): bool
    {
        $actions = $this->getMobileActionColumns();

        return 1 === \count($actions) && DataTableColumnType::Actions === $actions[0]->type;
    }

    /**
     * CSS order of a card field: columns in `mobileColumnOrder` get a negative order so they come first.
     */
    public function mobileOrder(DataTableColumn $column): ?int
    {
        if (!$this->isMobileCards()) {
            return null;
        }

        $position = array_search($column->key, $this->mobileColumnOrder, true);

        return false === $position ? null : (int) $position - \count($this->mobileColumnOrder);
    }

    /** Translation key of the card label: `mobileLabel` when set, otherwise the header label. */
    public function mobileLabelText(DataTableColumn $column): string
    {
        $label = $column->option('mobileLabel');

        return \is_string($label) && '' !== $label ? $label : $column->label;
    }

    /**
     * Row actions move into the card's "more" menu: `actions` columns, and custom columns with `mobileAction`.
     */
    public function isMobileAction(DataTableColumn $column): bool
    {
        return $this->isMobileCards()
            && (DataTableColumnType::Actions === $column->type || true === $column->option('mobileAction'));
    }

    /**
     * @return list<DataTableColumn>
     */
    public function getMobileActionColumns(): array
    {
        return array_values(array_filter($this->getVisibleColumns(), $this->isMobileAction(...)));
    }

    /**
     * The first action cell holds the card menu with the items of every action column.
     */
    public function isMobileActionMenu(DataTableColumn $column): bool
    {
        $first = $this->getMobileActionColumns()[0] ?? null;

        return null !== $first && $first->key === $column->key;
    }

    /**
     * @return list<array{column: DataTableColumn, sortKey: string, selected: bool}>
     */
    public function getSortChoices(): array
    {
        $choices = [];
        foreach ($this->orderedColumns() as $column) {
            if (!$column->sortable) {
                continue;
            }

            $choices[] = [
                'column' => $column,
                'sortKey' => $column->resolvedSortKey(),
                'selected' => $this->isSortedBy($column),
            ];
        }

        return $choices;
    }

    public function getSelectedSortDirection(): string
    {
        return 'asc' === $this->orderBy ? 'asc' : 'desc';
    }

    /**
     * @return list<int>
     */
    public function getPageSizes(): array
    {
        return self::PAGE_SIZES;
    }

    /**
     * @return array<string, string>
     */
    public function getTurboPaginationLinkAttributes(): array
    {
        if (null === $this->turboFrame || '' === $this->turboFrame) {
            return [];
        }

        return ['data-turbo-frame' => $this->turboFrame];
    }

    public function getSortFormAction(): string
    {
        $route = $this->getResolvedPaginationRoute();
        if (null === $route) {
            return '#';
        }

        $request = $this->currentRequest();
        $routeParams = $request instanceof Request ? $request->attributes->get('_route_params', []) : [];
        if (!\is_array($routeParams)) {
            $routeParams = [];
        }

        return $this->urlGenerator->generate($route, $routeParams);
    }

    /**
     * @return list<array{name: string, value: string}>
     */
    public function getSortFormHiddenFields(): array
    {
        $request = $this->currentRequest();
        $query = $request instanceof Request ? $request->query->all() : [];
        foreach ([$this->sortByParam, $this->orderByParam, $this->limitParam, $this->pageParam, ...self::DROP_QUERY_KEYS] as $key) {
            unset($query[$key]);
        }

        return $this->flattenQueryFields($query);
    }

    public function sortResetUrl(): string
    {
        return $this->buildUrl([
            $this->sortByParam => null,
            $this->orderByParam => null,
            $this->limitParam => null,
        ], dropPagination: true);
    }

    public function columnResetUrl(): string
    {
        return $this->buildUrl([
            $this->columnVisibilityParam => null,
            $this->columnOrderParam => null,
        ], dropPagination: true);
    }

    public function isPreferenceEnabled(): bool
    {
        return null !== $this->preferenceKey
            && '' !== $this->preferenceKey
            && null !== $this->preferenceSaveUrl
            && '' !== $this->preferenceSaveUrl
            && null !== $this->preferenceCsrfToken;
    }

    /**
     * @return list<string>
     */
    public function getResolvedColumnOrder(): array
    {
        return array_map(
            static fn (DataTableColumn $column): string => $column->key,
            $this->orderedColumns(),
        );
    }

    /**
     * @return list<mixed>
     */
    public function getRowItems(): array
    {
        if (null !== $this->rows) {
            return $this->iterableToList($this->rows);
        }

        return $this->paginator?->getItems() ?? [];
    }

    public function hasRows(): bool
    {
        return [] !== $this->getRowItems();
    }

    public function isCursorPaginator(): bool
    {
        return $this->paginator instanceof CursorPaginationInterface;
    }

    /**
     * Numbered (offset) pagination, rendered as page links through ux_pagination.
     */
    public function isUxPaginator(): bool
    {
        return $this->paginator instanceof PaginationInterface && !$this->isCursorPaginator();
    }

    public function getPageSize(): int
    {
        return $this->paginator?->getItemsPerPage() ?? 25;
    }

    public function getShouldShowFooter(): bool
    {
        return !$this->withheld && $this->showPaginationFooter && $this->paginator instanceof PaginationInterface && $this->hasRows();
    }

    /**
     * @param object|array<string, mixed> $row
     */
    public function cellValue(object|array $row, DataTableColumn $column): mixed
    {
        return $this->valueResolver->resolve($row, $column);
    }

    /**
     * @param object|array<string, mixed> $row
     */
    public function badgeView(object|array $row, DataTableColumn $column): BadgeView
    {
        $palette = $column->option('badgePalette');
        $paletteName = \is_string($palette) ? $palette : null;

        return $this->badgePalette->resolve($paletteName, $this->valueResolver->enumValue($this->cellValue($row, $column)));
    }

    /**
     * @param object|array<string, mixed> $row
     */
    public function badgeNumber(object|array $row, DataTableColumn $column): mixed
    {
        $property = $column->option('numberProperty');
        if (!\is_string($property) || '' === $property) {
            return null;
        }

        return $this->valueResolver->read($row, $property);
    }

    /**
     * The actions this row offers, with their links: the primary action and the items of the "more" menu.
     *
     * @param object|array<string, mixed> $row
     *
     * @return array{primary: array{action: DataTableRowAction, url: string}|null, more: list<array{action: DataTableRowAction, url: string}>}
     */
    public function rowActionsFor(object|array $row): array
    {
        $primary = null;
        $more = [];
        $hasPrimary = false;
        foreach ($this->rowActions as $config) {
            $action = DataTableRowAction::fromMixed($config);
            if ($action->primary && $hasPrimary) {
                throw new \InvalidArgumentException('A DataTable row has at most one primary action.');
            }
            $hasPrimary = $hasPrimary || $action->primary;

            if (null !== $action->visibleProperty && !$this->valueResolver->read($row, $action->visibleProperty)) {
                continue;
            }
            $params = $this->resolveRouteParams($row, $action->routeParams);
            if (null === $params) {
                continue;
            }

            $item = ['action' => $action, 'url' => $this->urlGenerator->generate($action->route, [...$action->query, ...$params])];
            if ($action->primary) {
                $primary = $item;
            } else {
                $more[] = $item;
            }
        }

        return ['primary' => $primary, 'more' => $more];
    }

    /**
     * @param object|array<string, mixed> $row
     */
    public function rowName(object|array $row): ?string
    {
        return $this->nameAt($row, $this->rowNameProperty);
    }

    /**
     * Name of the record for the accessible name of an icon link: the row value at `actionNameProperty` (#3001).
     *
     * @param object|array<string, mixed> $row
     */
    public function actionRecordName(object|array $row, DataTableColumn $column): ?string
    {
        return $this->nameAt($row, $column->option('actionNameProperty'));
    }

    /**
     * @param object|array<string, mixed> $row
     */
    private function nameAt(object|array $row, mixed $property): ?string
    {
        if (!\is_string($property) || '' === $property) {
            return null;
        }

        $name = $this->valueResolver->scalar($this->valueResolver->read($row, $property));

        return '' === $name ? null : $name;
    }

    /**
     * @param object|array<string, mixed> $row
     */
    public function cellHref(object|array $row, DataTableColumn $column): ?string
    {
        $route = $column->option('route');
        if (!\is_string($route) || '' === $route) {
            return null;
        }

        $params = $column->option('routeParams', []);
        if (!\is_array($params)) {
            $params = [];
        }

        $resolved = $this->resolveRouteParams($row, $params);

        return null === $resolved ? null : $this->urlGenerator->generate($route, $resolved);
    }

    /**
     * @param object|array<string, mixed> $row
     * @param array<mixed>                $params route parameter => row property
     *
     * @return array<string, string>|null null when the row has no value for a parameter
     */
    private function resolveRouteParams(object|array $row, array $params): ?array
    {
        $resolved = [];
        foreach ($params as $name => $property) {
            if (!\is_string($name) || !\is_string($property)) {
                continue;
            }
            $scalar = $this->valueResolver->scalar($this->valueResolver->read($row, $property));
            if (null === $scalar || '' === $scalar) {
                return null;
            }
            $resolved[$name] = $scalar;
        }

        return $resolved;
    }

    /**
     * @param object|array<string, mixed> $row
     */
    public function rowCssClass(object|array $row): string
    {
        $classes = $this->rowLink ? ['data-table-row--link'] : [];
        if (null !== $this->rowClassProperty && null !== $this->rowClass && $this->valueResolver->read($row, $this->rowClassProperty)) {
            $classes[] = $this->rowClass;
        }

        return implode(' ', $classes);
    }

    public function sortUrl(DataTableColumn $column): string
    {
        $sortKey = $column->resolvedSortKey();
        $nextOrder = $this->sortBy === $sortKey && 'asc' === $this->orderBy ? 'desc' : 'asc';

        return $this->sortUrlFor($column, $nextOrder);
    }

    private function sortUrlFor(DataTableColumn $column, string $order): string
    {
        return $this->buildUrl([
            $this->sortByParam => $column->resolvedSortKey(),
            $this->orderByParam => $order,
        ], dropPagination: true);
    }

    public function isSortedBy(DataTableColumn $column): bool
    {
        return $this->sortBy === $column->resolvedSortKey();
    }

    public function sortDirection(DataTableColumn $column): ?string
    {
        if (!$this->isSortedBy($column)) {
            return null;
        }

        return 'desc' === $this->orderBy ? 'descending' : 'ascending';
    }

    /**
     * @return list<array{size: int, url: string, active: bool}>
     */
    public function getPageSizeLinks(): array
    {
        $pageSize = $this->getPageSize();
        $links = [];
        foreach (self::PAGE_SIZES as $size) {
            $params = [$this->limitParam => $size];
            if ($this->isCursorPaginator()) {
                $params[$this->cursorParam] = null;
            } else {
                $params[$this->pageParam] = 1;
            }

            $links[] = [
                'size' => $size,
                'url' => $this->buildUrl($params, dropPagination: $this->isCursorPaginator()),
                'active' => $size === $pageSize,
            ];
        }

        return $links;
    }

    /**
     * Links are built here rather than taken from the paginator so they keep this
     * table's route, filters, sort and page size for every cursor implementation.
     */
    public function cursorPreviousUrl(): ?string
    {
        if (!$this->paginator instanceof CursorPaginationInterface) {
            return null;
        }

        return $this->cursorUrl($this->paginator->getPreviousCursor());
    }

    public function cursorNextUrl(): ?string
    {
        if (!$this->paginator instanceof CursorPaginationInterface) {
            return null;
        }

        return $this->cursorUrl($this->paginator->getNextCursor());
    }

    private function cursorUrl(?string $cursor): ?string
    {
        if (null === $cursor || '' === $cursor) {
            return null;
        }

        return $this->buildUrl([$this->cursorParam => $cursor], dropPagination: true);
    }

    public function getResolvedPaginationRoute(): ?string
    {
        if (null !== $this->paginationRoute && '' !== $this->paginationRoute) {
            return $this->paginationRoute;
        }

        $request = $this->currentRequest();
        if (!$request instanceof Request) {
            return null;
        }

        $route = $request->attributes->get('_route');

        return \is_string($route) && '' !== $route ? $route : null;
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function buildUrl(array $overrides, bool $dropPagination): string
    {
        $route = $this->getResolvedPaginationRoute();
        if (null === $route) {
            return '#';
        }

        $request = $this->currentRequest();
        $query = $request instanceof Request ? $request->query->all() : [];
        $routeParams = $request instanceof Request ? $request->attributes->get('_route_params', []) : [];
        if (!\is_array($routeParams)) {
            $routeParams = [];
        }

        if ($dropPagination) {
            foreach ([$this->pageParam, ...self::DROP_QUERY_KEYS] as $key) {
                unset($query[$key]);
            }
        }

        $parameters = array_merge($routeParams, $query, $overrides);
        foreach ($parameters as $key => $value) {
            if (null === $value) {
                unset($parameters[$key]);
            }
        }

        return $this->urlGenerator->generate($route, $parameters);
    }

    private function currentRequest(): ?Request
    {
        $request = $this->requestStack->getCurrentRequest();

        return $request instanceof Request ? $request : null;
    }

    /**
     * @return list<string>|null
     */
    private function selectedColumnKeys(): ?array
    {
        if (!$this->columnVisibilityEnabled) {
            return null;
        }

        $request = $this->currentRequest();
        if (!$request instanceof Request || !$request->query->has($this->columnVisibilityParam)) {
            return null;
        }

        $query = $request->query->all();
        $value = $query[$this->columnVisibilityParam] ?? '';
        if (!\is_string($value)) {
            return [];
        }

        $available = [];
        foreach ($this->normalizedColumns() as $column) {
            if ($column->configurable) {
                $available[$column->key] = true;
            }
        }

        $selected = [];
        foreach (explode(',', $value) as $key) {
            $key = trim($key);
            if (isset($available[$key]) && !\in_array($key, $selected, true)) {
                $selected[] = $key;
            }
        }

        return $selected;
    }

    /**
     * @return list<string>|null
     */
    private function requestedColumnOrder(): ?array
    {
        if (!$this->columnOrderingEnabled) {
            return null;
        }
        if (null !== $this->columnOrder) {
            return $this->columnOrder;
        }

        $request = $this->currentRequest();
        if (!$request instanceof Request || !$request->query->has($this->columnOrderParam)) {
            return null;
        }

        $query = $request->query->all();
        $value = $query[$this->columnOrderParam] ?? '';
        if (!\is_string($value)) {
            return [];
        }

        return array_values(array_unique(array_filter(
            array_map(trim(...), explode(',', $value)),
            static fn (string $key): bool => '' !== $key,
        )));
    }

    /**
     * @return list<DataTableColumn>
     */
    private function orderedColumns(): array
    {
        $columns = $this->normalizedColumns();
        $requested = $this->requestedColumnOrder();
        if (null === $requested) {
            return $columns;
        }

        // Only columns the picker lists can move; fixed columns (e.g. an icon) keep their slot.
        $movable = [];
        foreach ($columns as $column) {
            if ($column->configurable || $column->required) {
                $movable[$column->key] = $column;
            }
        }

        $orderedMovable = [];
        foreach ([...$requested, ...array_keys($movable)] as $key) {
            if (isset($movable[$key]) && !isset($orderedMovable[$key])) {
                $orderedMovable[$key] = $movable[$key];
            }
        }
        $orderedMovable = array_values($orderedMovable);

        $ordered = [];
        $next = 0;
        foreach ($columns as $column) {
            $ordered[] = isset($movable[$column->key]) ? $orderedMovable[$next++] : $column;
        }

        return $ordered;
    }

    private function columnVisibilityUrl(DataTableColumn $toggled): string
    {
        $selected = $this->selectedColumnKeys();
        if (null === $selected) {
            $selected = [];
            foreach ($this->normalizedColumns() as $column) {
                if ($column->configurable && $column->visible) {
                    $selected[] = $column->key;
                }
            }
        }

        $position = array_search($toggled->key, $selected, true);
        if (false === $position) {
            $selected[] = $toggled->key;
        } else {
            unset($selected[$position]);
        }

        $ordered = [];
        foreach ($this->orderedColumns() as $column) {
            if (\in_array($column->key, $selected, true)) {
                $ordered[] = $column->key;
            }
        }

        return $this->buildUrl([
            $this->columnVisibilityParam => implode(',', $ordered),
        ], dropPagination: true);
    }

    private function columnMoveUrl(DataTableColumn $column, int $offset): string
    {
        if (!$this->columnOrderingEnabled) {
            return '#';
        }

        $order = array_map(
            static fn (DataTableColumn $item): string => $item->key,
            $this->orderedColumns(),
        );
        $index = array_search($column->key, $order, true);
        if (false === $index) {
            return '#';
        }

        $target = $index + $offset;
        if ($target < 0 || $target >= \count($order)) {
            return '#';
        }

        [$order[$index], $order[$target]] = [$order[$target], $order[$index]];

        return $this->buildUrl([
            $this->columnOrderParam => implode(',', $order),
        ], dropPagination: true);
    }

    /**
     * @return list<DataTableColumn>
     */
    private function normalizedColumns(): array
    {
        if (null === $this->columns) {
            return [];
        }

        $normalized = [];
        foreach ($this->columns as $column) {
            $normalized[] = DataTableColumn::fromMixed($column);
        }

        return $normalized;
    }

    /**
     * @param array<array-key, mixed> $query
     *
     * @return list<array{name: string, value: string}>
     */
    private function flattenQueryFields(array $query, string $prefix = ''): array
    {
        $fields = [];
        foreach ($query as $key => $value) {
            $name = '' === $prefix ? (string) $key : $prefix.'['.$key.']';
            if (\is_array($value)) {
                $fields = [...$fields, ...$this->flattenQueryFields($value, $name)];
                continue;
            }
            if (!\is_scalar($value)) {
                continue;
            }

            $fields[] = ['name' => $name, 'value' => (string) $value];
        }

        return $fields;
    }

    /**
     * @param iterable<mixed> $items
     *
     * @return list<mixed>
     */
    private function iterableToList(iterable $items): array
    {
        if (\is_array($items)) {
            return array_values($items);
        }

        return iterator_to_array($items, false);
    }
}
