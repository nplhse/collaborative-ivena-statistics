# Shared Twig components

Shared UI primitives live in `src/Shared/UI/Twig/Components/` with templates under `src/Shared/UI/Twig/templates/components/`.

Use these instead of copying Tabler page-header, card, modal, badge, alert, filter-badge, filter-offcanvas, or table markup. DataTable renders its own card chrome and does not compose `Card`.

| Need | Use |
|------|-----|
| Page title, scope or period context, and primary actions | `PageHeader` |
| Tabs or a side menu between the sections of one page | [`SectionNav`](#sectionnav) |
| A content section | `Card` |
| A card with one chart that may be withheld | [`ChartCard`](#chartcard) |
| A single key figure, optionally with a change | `KpiCard` |
| An entity or catalog list (Explore, Import, Users) | `DataTable` |
| A statistics ranking (Top Lists, Insights directories) | [`Statistics:RankingTable`](../04-features/statistics/ranking-table.md) |
| Navigation through editorial pages (full tree or a section) | [`Content:PageNavigation`](../04-features/content/page-navigation.md) |
| An empty result set | `EmptyState` |
| Content that is withheld but keeps the page layout | [`Placeholder`](#placeholder) |
| For which part of a period data exists | [`CoverageMonthGrid`, `CoverageGaps`, `CoverageLegend`](#data-coverage) |
| A block with an expensive calculation that loads after the page | [`LazyFrame`](#lazyframe) |
| A notice, flash, or validation message | `Alert` |
| A short status | `Badge` |
| A user's generated avatar (initials or neutral icon) | [`UserAvatar`](#useravatar) (User context) |
| The decision bar or the skip link of a review page | [`ReviewActionBar`, `ReviewSkipLink`](#reviewactionbar-and-reviewskiplink) |
| Currently applied filters | `ActiveFilters` |
| A dialog or a destructive confirmation | `Modal` or `ConfirmModal` |
| Events in time order with optional expandable details | `Timeline` and `TimelineItem` |

## What the components guarantee

The caller can rely on the second column and has to provide the third (#2999). The exact HTML, the class names and the
colours are not part of the contract.

| Component | Guarantees | Task of the caller |
|---|---|---|
| `PageHeader` | one `h1` around the title; order and wrapping of the actions | a title without its own heading element; one use per page; actions in the slot of their role |
| `Card` | a title of the given level; the same look on each level | the correct `headingLevel`; no interactive element inside a linked card |
| `ChartCard` | as `Card`; no chart, actions or data attributes when `withheld`; the download button | released data; an accessible name for the chart |
| `KpiCard` | layout of label, figure, unit and change | a formatted value, or a `format`; the population if it differs from the page |
| `DataTable` | a title of the given level; `scope` and `aria-sort` on the column headers; sorting and paging by URL | the columns; the correct `headingLevel` |
| `Modal`, `ConfirmModal`, `FilterDrawer` | an `h2` as title that names the dialog; focus moves in and back; Escape closes | a trigger; a title |
| `Alert` | role `alert` for `danger` and `warning`, otherwise `status`; no heading | a text with the reason and the next step |
| `EmptyState` | icon and layout; no heading | a text with the reason; a next step the user is allowed to take |

## Alert

Canonical status, validation, flash, and inline notice block. Markup follows Tabler’s alert pattern: `.alert` as the flex row, optional `.alert-icon` + `icon alert-icon` SVG, and `.alert-heading` for `title`.

Use for:

- Symfony flash messages
- Form and authentication errors
- Inline warnings and info notices (insufficient data, coverage, export estimate)

Do **not** use for:

- Empty states and empty-state calls to action — use `EmptyState`
- Confirmations and dialogs — use `Modal` or `ConfirmModal`
- Status chips — use `Badge`
- Active filter bars — use `ActiveFilters`

### API

| Property | Default | Notes |
|----------|---------|--------|
| `type` | `info` | `info`, `success`, `warning`, `danger`. Aliases: `error`, `validation` → `danger`. Unknown values fall back to `info`. |
| `message` | `''` | Backwards-compatible string body |
| `title` | `null` | Optional title. It is no heading, because an alert can appear anywhere on the page. |
| `icon` | `auto` | `auto` (type icon), `none`, or a Tabler name such as `tabler:notes`. Renders Tabler’s `alert-icon` markup. |
| `dismissible` | `false` | Close button with `action.close` |
| `important` | `false` | Adds `alert-important` (flash messages) |

Slots: `content` (default renders `message`) and `actions`. Extra HTML attributes (`class`, `data-testid`) are merged onto the root element.

```twig
<twig:Alert type="warning" title="Check the current period">
    No allocations match the selected filters.
</twig:Alert>
```

Flash mapping lives in `@Shared/_includes/flash_messages.html.twig`. Controllers may flash `error`; the component maps that to `danger`. Pass the body with `:message` — the default slot is rendered in the component context, so a parent variable named `message` is shadowed by the empty prop.

## ActiveFilters

Reusable bar for **currently applied filters**. It composes `Alert` (`type="info"`) and is not a second notice primitive. Selecting filters is `FilterDrawer` / `FilterDrawerTrigger`.

Pass already translated `{label, value}` pairs. Domain mapping stays outside the component:

- Explore / Import / User lists: `@Shared/_macros/filters.html.twig`
- Statistics drawer: `StatisticsDrawerFilterBadgePresenter`

Do **not** put reset-filter calls to action here — those belong on `EmptyState`. Do **not** reuse these chips as status badges — use `Badge`. Explore DataTable cells keep their existing markup, including `@Shared/_macros/badges.html.twig`.

```twig
<twig:ActiveFilters
    :badges="[{ label: 'Hospital', value: 'Kiel' }]"
    data-testid="statistics-filters-active"
/>
```

Empty `badges` renders nothing.

## Timeline and TimelineItem

A vertical list of events, newest or oldest first as the caller orders them. Presentation only: the
caller decides order and grouping, the components know nothing about the data. First used by the audit
timeline (#955).

`Timeline` renders an `<ol>`; `label` sets its `aria-label`, `nested` draws a dashed line for a timeline
inside an expanded item.

`TimelineItem` renders one `<li>`:

| Property | Default | Notes |
|----------|---------|-------|
| `icon` | `tabler:circle` | UX icon of the marker; decorative (`aria-hidden`) |
| `category` | `null` | Visible label next to the time. Always set it: categories must not rely on colour alone |
| `time` | `null` | Shown in `timezone` with `timeFormat`; the `datetime` attribute is UTC |
| `timezone` / `timeFormat` | `Europe/Berlin` / `d.m.Y H:i:s` | |
| `tone` | `default` | `default`, `primary`, `success`, `warning`, `danger`, `muted`; colours the marker only |
| `detailsUrl` | `null` | Details loaded on first expansion by the Stimulus controller `timeline-details`. Without JavaScript, or when loading fails, a link to the URL stays |
| `detailsLabel` / `detailsErrorLabel` | English texts | Pass translated texts |
| `open` | `false` | Start expanded |

Slots: `content` is the summary line, `body` holds details rendered with the page. An item with `body` or
`detailsUrl` becomes a `<details>` element whose `<summary>` is the summary line, so it opens with Enter or
Space and announces its state. Keep links out of `content` in that case; put them in the details.

```twig
<twig:Timeline label="Changes">
    <twig:TimelineItem icon="tabler:pencil" category="Changed" :time="entry.occurredAt"
        :detailsUrl="path('app_admin_dashboard_audit_entry_details', {id: entry.id})">
        Hospital #12
    </twig:TimelineItem>
</twig:Timeline>
```

The styles (`.timeline-*`) live in `assets/styles/admin-kpi.css`, because only admin pages use the
component so far. A frontend page that uses it needs them in its own stylesheet.

## FilterDrawer and FilterDrawerTrigger

Bootstrap Offcanvas for **selecting** filters. Not a Live Component: Apply is a GET form, so filter state stays on the URL. `FilterDrawerTrigger` is the header button (optional clear). `FilterDrawer` is the shell (sticky Apply / Cancel / Reset footer). Page-specific fields go in the default content block.

Use for Explore lists, Import, Users, and Statistics. Reset is a consumer-provided URL, not a component default.

Do **not** use for:

- Showing currently applied filters — use `ActiveFilters`
- Empty-state calls to action — use `EmptyState` — or status chips (#576)

### Query keys on Apply

Three groups:

1. **Drawer fields** — named inputs in the content block (the selected filters).
2. **`keepQueryKeys`** — whitelist of outer state copied as hidden inputs (typically `search`, `sortBy`, `orderBy`). Use this on list pages.
3. **Always dropped** — `page`, `cursor`, `after`, `before`. Applying filters always returns to the first page.

`preserveQuery` + `omitQueryKeys` is the Statistics shortcut: copy every remaining scalar query key except the drawer fields (and except the always-dropped pagination keys). Do not use `preserveQuery` on paginated lists. Empty `type="date"` fields are omitted on Apply, so optional date ranges stay unset unless the user fills them.

```twig
<twig:FilterDrawerTrigger
    drawerId="hospital-filters"
    :activeCount="activeFilterCount"
/>

<twig:FilterDrawer
    id="hospital-filters"
    formId="hospital-filter-form"
    formAction="{{ path('app_explore_hospital_list') }}"
    :keepQueryKeys="['search', 'sortBy', 'orderBy']"
>
    {# page-specific selects #}
</twig:FilterDrawer>
```

## ChoiceSwitch

A switch between a few choices of which one is active, for example the period of a page or the type of a chart (#3164).
From `breakpoint` upward (default `md`) it is a button group. Below it, three or more choices become a dropdown whose button names the
current choice; two choices stay a button group. The dropdown repeats the choices, so `testId` marks only the button
group and `<testId>-menu` the menu button. The component is not part of the
[plugin API](../02-architecture/plugin-api.md#twig-components) yet.

```twig
<twig:ChoiceSwitch
    label="{{ 'kpi.period.label'|trans({}, 'admin') }}"
    :choices="[
        {label: '30 days', active: true, href: '/?period=30'},
        {label: '90 days', active: false, href: '/?period=90'},
        {label: 'All', active: false, href: '/?period=all'},
    ]"
/>
```

- A choice with `href` is a link, every other choice a button. `attributes` (for example `data-action`) go to the button
  and to the menu entry. `icon` and `badge` are optional.
- `clientSide`: set it when a Stimulus controller changes the choice without a new response. The controller marks the
  active choice (`active`, `aria-pressed`) on all its targets, and the component updates the name on the menu button.
  A Live Component does not need it. The controller
  `choice-switch` is registered for the admin area in `assets/admin-kpi.js`.
- Admin pages set `menuButtonClass="btn-secondary"`, because EasyAdmin styles its buttons with a colour class.
- `fullWidth` stretches the button group, the menu button and the menu to the width of their container.
- `iconOnly` shows only the icons in the button group; the menu always shows the names.

## PageHeader

Canonical page title row: title, optional pretitle, optional description, optional context, and primary actions. Markup follows Tabler’s `.page-header` inside `container-xl`. Breadcrumbs and a trailing meta slot (for example the data-quality indicator) sit above the title row. The site navbar is a different header and stays outside this component.

Use for analysis pages and Explore/Import DataTable lists instead of copying `.page-header` chrome. Put the list result count in `context` (`#page-result-count`) and search, filters, or other toolbar controls in `actions`.

### Title

The component writes the title as `<h1 class="page-title">`, the only `h1` of the page (#2999). Pass the text as `title`.
Use the `title` slot only when the title needs markup, for example an icon after the name: its content goes inside the
`h1`, so it holds inline elements and no heading, block or list. `titleTestId` applies in both cases. The meta line of a
detail page belongs into `context`.

Editorial pages, help articles and blog posts do not use the component. They write their own `h1` at 24 px, because the
headlines in their text would otherwise be larger than the title.

### Description

`description` is one short line below the title that says what the page shows (#1765). The page passes only the text;
the component renders it in one style (`.page-header__description`, test id `page-header-description`). The `context`
slot is for content that changes with the page: the result count, the period, badges.

- **Overview and entry pages** get a description, also when the title is short and clear (settings, sitemap, tools,
  the statistics entry pages). It rounds off the header.
- **Other pages** get one only when it adds context the title and pretitle do not give. A text that only repeats the
  title is left out. Lists, detail pages, edit forms and work lists usually have none.
- **Admin pages** get none (#1494).
- **Style:** one sentence of at most about 90 characters, so it takes at most two lines on a phone. Formal "Sie" in
  German, no repetition of the title, no "Hier können Sie …", no semicolons, no colon lists. Instructions for using the
  page (how to fill in a form, what a checkbox does) belong next to the controls, not into the description.

The `actions` slot contains only the buttons. The component wraps them in `col-auto ms-auto d-print-none` and `btn-list`. Set `actionsClass` when the toolbar needs a different layout, as the Analysis Explorer does.

### Layout on small screens

Since #954 the header follows one set of rules at every width. The CSS is in `assets/styles/page-header.css`.

- **The title is never covered.** From 768 px it keeps at least 18rem next to the actions. When the actions do not
  fit beside it, they wrap into a row of their own below the title; the title then uses the full width.
- **Phones (below 768 px):** the actions are laid out in parts. The tools (leading actions and the "More" menu, plus
  the primary action when no trailing action sits between them) stay next to the title when the title fits on one
  line beside them, and otherwise move below it, right-aligned. Pretitle and context lines do not count; they wrap
  within the width the title leaves. The context block is rendered in one wrapper (`.page-header__context`), so a
  badge placed directly in it keeps its text; a badge wider than the title wraps (#2425). Trailing actions (scope, period) always take a full row of their own, and a
  primary action after them gets its own right-aligned row. Nothing wraps only for the sake of it.
- **Action slots, in this order at every width:**
  - `actions`: leading actions such as the filter drawer trigger.
  - `secondaryActions`: links to related views and mode switches such as "Compare". From xl (1200 px) they sit
    inline. Below xl they move into a "More" dropdown (`page_header.more`, test ids `page-header-more-toggle` and
    `page-header-more-menu`). The toggle reads "More" with a caret on tablets and shows only an icon on phones.
  - `utilityActions`: print and help, in that order. They follow the secondary actions: inline from xl as one button
    group, and at the
    end of the "More" menu below xl, separated by a divider (test id `page-header-more-utilities`). A group that holds
    only the print action, which `print.css` hides on pages without lazily loaded sections, is hidden with it, and so
    is a "More" menu left without entries.
  - `trailingActions`: controls that set the page's context, such as the statistics scope and period selector or a
    hospital selection. A list's search field belongs to the list, not here: see [DataTable](#search-field).
  - `primaryActions`: the page's primary action (`btn-primary`, for example "New import"), last in the row as is
    usual in Tabler.
- **Each action is rendered once.** The dropdown dissolves at xl (`display: contents`), so ids and test ids stay
  unique. Below xl, buttons in the menu are styled as menu entries. Icon-only buttons (`btn-icon`) show their
  `aria-label` as the entry's text, so give them one.
- **Phones:** the "More" toggle and `FilterDrawerTrigger` show only their icons; the filter's count and clear
  button stay. Both names
  stay visually hidden for screen readers.
- Do not hide actions on small screens (`d-none d-sm-inline`). Move them into `secondaryActions` instead.
- **Detail pages** (a hospital, an import, an explore entry, a closure event) put their avatar or icon into the
  `leading` slot, their name into `title` and the meta line into `context`. Below 768 px the avatar is hidden, so the title gets
  the full width. Detail pages have no "Back to list" button: the breadcrumbs lead back to the list.
- **Breadcrumbs on phones:** below 768 px `Breadcrumbs` shows only a back link ("‹ parent page") to the nearest
  entry with a `path`; the current page is already named by the title and the area bar. From 768 px the full trail
  is shown. Pages without a linked parent keep the trail at every width.

### API

| Property | Default | Notes |
|----------|---------|--------|
| `title` | `null` | Rendered as `h1.page-title`, see [Title](#title) |
| `pretitle` | `null` | Optional `page-pretitle` |
| `description` | `null` | One short line below the title, see [Description](#description) |
| `titleTestId` | `null` | `data-testid` on the title |
| `pretitleTestId` | `null` | `data-testid` on the pretitle |
| `class` | `null` | Extra classes on `.page-header` |
| `actionsClass` | `btn-list` | Class of the actions wrapper |
| `actionsTestId` | `null` | `data-testid` on the actions wrapper |

Slots: `breadcrumbs`, `meta`, `leading`, `title`, `context`, `actions`, `secondaryActions`, `utilityActions`, `trailingActions`, `primaryActions`. The breadcrumbs/meta row is omitted when both slots are empty; the "More" menu is omitted when `secondaryActions` and `utilityActions` are empty. Statistics header buttons are split into `@Statistics/_header_primary_actions.html.twig` (filter drawer trigger) for `actions`, `@Statistics/_header_secondary_actions.html.twig` (related views, compare) for `secondaryActions`, `@Statistics/_header_utility_actions.html.twig` (print, help) for `utilityActions` and `@Statistics/_header_scope_actions.html.twig` (scope and period) for `trailingActions`. `@Statistics/_header_actions.html.twig` renders all four in one row, and `@Statistics/_header_controls.html.twig` adds the column wrapper, for pages that have not moved to `PageHeader` yet.

```twig
<twig:PageHeader
    :pretitle="'stats.case_flow.pretitle'|trans({}, 'statistics')"
    :title="'stats.case_flow.title'|trans({}, 'statistics')"
    titleTestId="stats-case-flow-heading-title"
>
    <twig:block name="breadcrumbs">
        <twig:Breadcrumbs :items="[{ label: t('link.statistics', {}, 'shared'), path: path('app_stats_dashboard') }]" />
    </twig:block>
    <twig:block name="actions">
        {{ include('@Statistics/_header_primary_actions.html.twig') }}
    </twig:block>
    <twig:block name="secondaryActions">
        {{ include('@Statistics/_header_secondary_actions.html.twig') }}
    </twig:block>
    <twig:block name="utilityActions">
        {{ include('@Statistics/_header_utility_actions.html.twig') }}
    </twig:block>
    <twig:block name="trailingActions">
        {{ include('@Statistics/_header_scope_actions.html.twig') }}
    </twig:block>
</twig:PageHeader>
```

```twig
<twig:PageHeader :title="'title.state.list'|trans({}, 'allocation')">
    <twig:block name="breadcrumbs">
        <twig:Breadcrumbs :items="[
            { label: t('link.explore', {}, 'shared'), path: path('app_explore_index') },
            { label: t('title.state.list', {}, 'allocation') }
        ]" />
    </twig:block>
    <twig:block name="context">
        {{ include('@Shared/components/data_table/_page_result_count.html.twig') }}
    </twig:block>
    <twig:block name="actions">
        {# search and FilterDrawerTrigger #}
    </twig:block>
</twig:PageHeader>
```

## SectionNav

In-page navigation between the sections or views of one page (#954): a tab bar (`variant: 'tabs'`, default) or a
grouped side menu (`variant: 'list'`) from `breakpoint` upward (default `md`), and below it a full-width dropdown
whose button names the active entry. Server-rendered Bootstrap dropdown, no custom JavaScript. With fewer than three
entries the tabs or list are shown at every width and no dropdown is rendered.

```twig
<twig:SectionNav
    class="mb-4"
    navClass="analytics-library-tabs"
    :items="[
        {label: 'Overview', url: path('…'), active: true, testId: 'stats-closure-tab-overview'},
        {label: 'Duration', url: path('…'), testId: 'stats-closure-tab-duration'},
        {label: 'Groups', url: path('…'), testId: 'stats-closure-tab-groups'},
    ]"
    :label="'stats.closure.tabs.label'|trans({}, 'statistics')"
    testId="stats-closure-tabs"
/>
```

- `items`: `label` (display text), `url`, optional `active`, `testId`, `group` (title of the group the entry
  belongs to; groups appear as subheaders in the list and as dropdown headers), `badge` with `badgeTestId` (a count
  after the label) and `attr` (extra link attributes, for example `data-turbo-frame`).
- `label` is the accessible name of the `nav` and is read before the active entry on the dropdown button; `caption`
  adds a visible title above the dropdown (side menus). `card` wraps the list variant in a card from the breakpoint.
- Test ids are only rendered on the tabs or list, so existing selectors keep matching one element.
- Use it for link-based sections only. Tabs that switch panes on the same page (`data-bs-toggle="tab"`) stay
  Bootstrap tabs; give them `flex-nowrap` inside an `overflow-x-auto` wrapper instead.

## Card

Canonical content section. Markup follows Tabler’s card: optional `.card-status-top`, a header with `.card-title` and `.card-actions`, an optional second header for a toolbar, `.card-body`, and an optional `.card-footer`.

Use for detail sections, forms, analysis cards, linked metric tiles, flush lists, and chart or map sections. Do **not** copy `.card` markup for those. Cards that have not moved yet — DataTable, split settings and edit shells, placeholders, KPI decks, and the orientation map — stay as they are until a page is rewritten.

`DataTable` does not wrap this component. Pagination belongs to `DataTable`, not to `Card`. The footer slot is generic content (a hint, an action, metadata). It does not render page numbers or a result count.

### API

| Property | Default | Notes |
|----------|---------|--------|
| `title` | `null` | Optional card title. The header is omitted when `title`, the `actions` slot, and the `header` slot are all empty. |
| `headingLevel` | `2` | Level of the title: `2`, `3` or `4`, see [Heading level](#heading-level). Other values give `2`. |
| `size` | `null` | `sm`, `md`, `lg` (`card-sm`, `card-md`, `card-lg`). Unknown values add no size class. |
| `padding` | `default` | `none` adds `p-0` on the body, for flush tables or nested cards. Unknown values stay padded. Ignored when `body` is false. |
| `status` | `null` | `primary`, `success`, `info`, `warning`, `danger`, `secondary`. Renders `card-status-top bg-{status}`. Unknown values render no stripe. |
| `class` | `null` | Extra classes on the root |
| `headerClass` | `null` | Extra classes on `.card-header`, for example `py-2` |
| `bodyClass` | `null` | Extra classes on `.card-body`, for example `pt-2` |
| `footerClass` | `null` | Extra classes on `.card-footer`, for example `mt-auto` |
| `href` | `null` | Renders an `<a class="card card-link">`. Blank values stay a `div`. Do not put further links or buttons inside a linked card. |
| `body` | `true` | `false` skips `.card-body` and prints the content directly, for a `list-group-flush` or a frame that owns the body |

Slots: `content` (default body), `header` (replaces the generated title row; slot markup is the direct content of `.card-header`), `actions` (`.card-actions` in the generated header), `toolbar` (second `.card-header` between the title row and the body), `footer` (`.card-footer`). Empty slots are omitted. A filled `header` slot ignores `title` and `actions`. Extra HTML attributes (`class`, `data-testid`) merge onto the root element.

Login and other auth forms keep their heading inside the body. A card header would change that centered layout.

Nested cards need no extra API: put an inner `Card` in the body. Use `padding="none"` when the inner content should sit flush.

### Heading level

`headingLevel` changes the element of the title (`h2`, `h3` or `h4`), never its look (#2999). `ChartCard` and
`DataTable` have the same property. Choose the level by the position of the card:

- directly below the page title: `2`, the default
- inside a section that has its own `h2`: `3`
- inside a subsection with an `h3`, or inside another card with a title: one below that title

A filled `header` slot ignores `headingLevel`: the caller writes the heading and chooses its level.

### Key figures

A single key figure goes into [`KpiCard`](#kpicard), which composes `Card`. Tiles that `KpiCard` cannot show yet,
such as two comparisons, a ratio badge or a progress bar, stay on `Card` with the body slot. Do not copy `.card` or
`.subheader` markup for them.

```twig
<twig:Card title="Imports" status="warning" data-testid="import-run">
    <twig:block name="actions">
        <a class="btn btn-sm" href="{{ path('app_import_new') }}">New</a>
    </twig:block>
    <twig:block name="toolbar">
        <div class="btn-list">…</div>
    </twig:block>
    …content…
    <twig:block name="footer">
        <span class="text-secondary">As of today</span>
    </twig:block>
</twig:Card>
```

A statistics header that is only a title uses `headerClass`. A title that is itself a link goes in the `header` slot. A linked tile sets `href`. A flush list sets `body` to false:

```twig
<twig:Card title="Gender" headerClass="py-2" data-testid="stats-indication-gender">
    …
</twig:Card>

<twig:Card :href="path('app_explore_allocation_list')" class="h-100 text-reset text-decoration-none">
    …
</twig:Card>

<twig:Card title="Recent posts" :body="false">
    <twig:block name="actions">
        <a class="btn btn-sm" href="{{ path('app_blog_index') }}">Blog</a>
    </twig:block>
    <div class="list-group list-group-flush">…</div>
</twig:Card>
```

## KpiCard

One key figure with an optional absolute change (#976). The markup follows Tabler's stat card:
- an optional avatar icon
- the label as `.subheader`
- the value as `.h1`
- the interquartile range of a median, as a badge
- the description, a supporting line such as a share
- a trend line: an icon and the signed delta, then the comparison label

It composes `Card`, so `href`, `class`, `data-testid` and other attributes behave as they do there. First used by
the dashboard metric cards (`@Content/dashboard/_metric_cards.html.twig`) and the monthly report
(`@Statistics/reports/types/monthly.html.twig`). The other KPI decks have not moved yet.

The component formats and presents; it never calculates or interprets. The caller supplies the prepared value, the
delta and whether a change is good or bad.

| Property | Default | Notes |
|----------|---------|--------|
| `label` | required | Already translated; mounting without it fails and names the prop (#1977) |
| `value` | `null` | Numbers use `format_number` with `fractionDigits`, so separators follow the locale. Strings are printed as given (pre-formatted durations, dates). `null` shows `—` and a hidden "not available"; `0` shows `0`. |
| `unit` | `null` | Suffix after the value, and after the delta unless `deltaUnit` is set |
| `interquartileRange` | `null` | First and third quartile of a median, `[q1, q3]`: a badge on its own line below the value, for example `IQR 52 – 79`, formatted like the value. The label names the median. Not for durations, which show the mean (#3326) |
| `description` | `null` | Supporting line between the value and the trend line |
| `icon` | `null` | UX icon name in an `avatar`, decorative |
| `delta` | `null` | Absolute change, in `deltaUnit` or the unit of the value. `null` renders no trend line. |
| `deltaUnit` | `null` | Suffix after the delta when it differs from `unit`, for example percentage points next to a `%` value or a relative `%` change next to a count. Falls back to `unit`. |
| `comparisonLabel` | `null` | Already translated, for example "last 30 days" |
| `colorizeTrend` | `false` | Colours the trend icon only; the delta and comparison label stay grey. Off: the icon is grey. On: up is green, down is red, unchanged stays grey. |
| `invertTrend` | `false` | With `colorizeTrend`, swaps green and red for figures where more is worse |
| `href` | `null` | Linked card, as in `Card` |
| `fractionDigits` | `0` | Maximum fraction digits for both `value` and `delta`. Trailing zeros are dropped: with `1`, `10.0` shows as `10` and `12.5` as `12.5`. |
| `format` | `null` | `share`: a numeric `value` is a percentage and follows the [share rules](design-guidelines.md#rounding-limits) (`format_share`, with its percent sign, for example `12,3 %` or `unter 0,1 %`); a whole share has no decimal (`25 %`, `100 %`); `unit` and `fractionDigits` then do not apply to the value, only to the delta (#2998). |
| `sparkline` | `[]` | Trend across the bottom of the card, oldest first: `list<{label, value}>`. Drawn by Tabler's sparkline (`.sparkline`, `data-bs-toggle="sparkline"`) as a thin, quiet line (`.kpi-sparkline` in `app.css`), one point per entry, so the caller decides how many points there are. Hovering a point shows its label and value (native `title` on a hover target that `getSparklinePoints()` places with Tabler's line geometry); the `tabler-sparkline` Stimulus controller also draws it on pages that Turbo renders later. Screen readers get the labels and values as text. Fewer than two points show nothing. |
| `withheld` | `false` | The figure is withheld (#1856): the label stays, a [`Placeholder`](#placeholder) replaces value, interquartile range, description, trend and sparkline, and screen readers hear "not shown". |

How the trend is shown:
- The direction comes from the sign of the delta after rounding to `fractionDigits`. With one fraction digit, `0.04`
  shows as an unchanged `0`, not as `+0.0` with an up arrow.
- Up shows `tabler:trending-up` and a `+`. Down shows `tabler:trending-down`. Unchanged shows `tabler:minus`.
- A visually hidden "Increase", "Decrease" or "No change" accompanies the icon, so the meaning never depends on colour.

Limitations:
- There is one delta per card.
- The delta shares `fractionDigits` with the value. A count with a relative change in one fraction digit passes the
  count as a pre-formatted string (see the monthly report, `@Statistics/reports/types/monthly.html.twig`).
- Several comparison periods and status stripes are not supported yet. Extend the component when a page needs them.
- The caller prepares the sparkline points; the component does not fill gaps or choose a period. The monthly report
  passes the allocations of up to six months (`MonthlyReportBuilder::TREND_MONTHS`, #1239).

A plain count:

```twig
<twig:KpiCard :label="'stats.case_flow.kpi.total_cases'|trans({}, 'statistics')" :value="1240" />
```

An increase with a coloured icon, as on the dashboard:

```twig
<twig:KpiCard
    :label="'dashboard.metric.users'|trans({}, 'content')"
    :value="metric.value"
    icon="tabler:users"
    :delta="metric.deltaLast30Days > 0 ? metric.deltaLast30Days : null"
    :comparisonLabel="'dashboard.metrics.last_30_days'|trans({}, 'content')"
    :colorizeTrend="true"
    data-testid="dashboard-metric-users"
/>
```

A coloured change where more is worse (translation keys and variables are illustrative):

```twig
<twig:KpiCard
    :label="'stats.reports.monthly.closed_departments'|trans({}, 'statistics')"
    :value="report.closedDepartments.count"
    :delta="report.closedDepartments.changeFromPreviousMonth"
    :comparisonLabel="'stats.reports.monthly.vs_previous_month'|trans({}, 'statistics')"
    :colorizeTrend="true"
    :invertTrend="true"
/>
```

A share with a change in percentage points, where the delta needs its own unit:

```twig
<twig:KpiCard
    :label="'stats.reports.monthly.kpi.with_physician'|trans({}, 'statistics')"
    :value="report.withPhysicianPercent"
    unit="%"
    :delta="report.withPhysicianMomPercent"
    :deltaUnit="'stats.unit.percentage_points.short'|trans({}, 'statistics')"
    :comparisonLabel="'stats.reports.monthly.kpi.mom'|trans({}, 'statistics')"
    :colorizeTrend="true"
    :fractionDigits="1"
/>
```

## Modal and ConfirmModal

`Modal` is Tabler’s dialog shell: `modal modal-blur fade`, a centered dialog, and a header with a close button (`action.cancel`). The default slot is the content after the header, so a Live Component can still render its own body and footer.

`ConfirmModal` is the destructive POST confirmation on that shell: hidden CSRF field, message, cancel, and a `btn-danger` submit. It uses `size="sm"` and is not scrollable.

Do **not** use either for filter selection (`FilterDrawer`) or for admin `window.confirm` dialogs.

### Modal API

| Property | Default | Notes |
|----------|---------|--------|
| `id` | — | Also used for `aria-labelledby` (`{id}-label`) |
| `title` | — | Title of the dialog, always an `h2` |
| `size` | `''` | `sm`, `lg`, `xl`, or empty |
| `scrollable` | `true` | Adds `modal-dialog-scrollable` |

Extra HTML attributes (`data-testid`) are merged onto the root element.

### ConfirmModal API

| Property | Default | Notes |
|----------|---------|--------|
| `id` | — | Passed through to `Modal` |
| `title` | — | Title of the dialog, always an `h2` |
| `message` | — | Body paragraph |
| `action` | — | Form `action` |
| `csrfToken` | — | `_token` hidden field |
| `confirmLabel` | — | Submit button |
| `cancelLabel` | — | Dismiss button |
| `size` | `sm` | Dialog size |

```twig
<twig:ConfirmModal
    id="import-delete-modal"
    :title="'import.delete.modal.title'|trans({}, 'import')"
    :message="'import.delete.modal.body'|trans({'%name%': import.name}, 'import')"
    :action="path('app_import_delete', {id: import.id})"
    :csrfToken="csrf_token('import_delete_' ~ import.id)"
    :confirmLabel="'import.delete.modal.confirm'|trans({}, 'import')"
    :cancelLabel="'action.cancel'|trans({}, 'messages')"
/>
```

## Badge

Canonical short status chip: `badge bg-{variant}-lt`. Tabler's `bg-{variant}-lt` sets both the light background and the text colour; Tabler has no `text-{variant}-lt-fg` class. For every `.badge.bg-{colour}-lt` (component or plain markup), `assets/styles/app.css` mixes the text colour towards black (light) or white (dark mode) so it reaches at least 4.5:1 (#1287); do not add `text-{colour}` classes for contrast. Not a notice (`Alert`) and not an applied-filter chip (`ActiveFilters`).

Variants: `secondary` (default), `green`, `red`, `yellow`, `azure`, `purple`, `blue`, `orange`. Unknown values fall back to `secondary`. Text comes from the default slot or `label`. Extra attributes (`class`, `data-testid`) merge onto the `span`.

Use for status on detail views and compact indicators, such as a profile role or the data-quality level in the page header.

Do **not** restyle Explore DataTable cells with this component. Hospital, urgency, and similar catalog values stay on `@Shared/_macros/badges.html.twig`.

```twig
<twig:Badge variant="green" data-testid="user-badge-self">
    {{ 'label.user.self_profile'|trans({}, 'user') }}
</twig:Badge>
```

## AdminObjectId

Internal numeric ID of an object for administrators (#1354): `src/Shared/UI/Twig/Components/AdminObjectId.php`, template `@Shared/components/AdminObjectId.html.twig`. Renders a `list-inline-item` ("ID 40", selectable, title "Internal ID, visible to administrators only.") only with `ROLE_ADMIN` and a non-null `id`; for everyone else it renders nothing. Put it as the first item of the detail page's header metadata (`list-inline list-inline-dots`), so the ID sits in the same place on every page. Extra attributes merge onto the item.

```twig
<div class="list-inline list-inline-dots text-secondary">
    <twig:AdminObjectId :id="hospital.id" />
    ...
</div>
```

To let administrators also open the page by that ID, mark its controller with `#[OpensById]` ([extension points](../02-architecture/extension-points.md#explore-detail-pages-open-by-id)).

## UserAvatar

Generated avatar of a user (#462), defined in the User context: `src/User/UI/Twig/Components/UserAvatar.php`, template `@User/components/UserAvatar.html.twig`. Tabler `avatar` markup, round by default.

- **Initials** come from the optional `User::$displayName`: first letter of the first and of the last whitespace-separated word, uppercased ("Michael Müller" → `MM`, "Ada" → `A`). Words that do not start with a letter are skipped.
- **Colour** is `PALETTE[userId % 8]` with `blue, azure, indigo, purple, pink, red, green, teal` as `bg-{colour}-lt`. The class `.user-avatar` in `assets/styles/app.css` mixes the initials towards black (light mode) or white (dark mode); measured on a card, every palette colour reaches at least 5:1 in both modes. Changing the palette order changes every user's colour.
- **Fallback:** without a display name, or for anonymous visitors, the avatar shows the `tabler:user` icon on Tabler's neutral avatar background.
- **Visibility:** `can_see_display_names()` and `user_display_name(displayName, username)` (`App\User\UI\Twig\UserDisplayNameExtension`) hold the one rule: signed-in viewers see display names and initials, anonymous visitors see the username and the icon. Use `user_display_name()` for the text next to the avatar.
- Nothing is stored and nothing is queried while rendering: pass a `User` or the scalar fields a DTO already carries.

| Property | Default | Notes |
|----------|---------|-------|
| `user` | `null` | `User` entity; wins over the scalar fields |
| `userId`, `displayName`, `username` | `null` | Scalars from a DTO (activity rows, directory, profile) |
| `size` | `sm` | `inline`, `xs`, `sm`, `md`, `lg`, `xl`; unknown values fall back to `sm`. `inline` scales with the surrounding font and keeps the line height (running text) |
| `decorative` | `true` | `aria-hidden` next to a visible name; `false` adds `role="img"`, `aria-label` and `title` |

Extra attributes (`class`, `data-testid`) merge onto the `span`.

Stacked lists (Tabler `avatar-list avatar-list-stacked`, for example the access card on the hospital page, `@Allocation/hospitals/_access_summary.html.twig`) get an opaque tint and a quarter overlap from `assets/styles/app.css`, so overlapping initials stay readable. Avatars without a visible name next to them use `decorative: false` with `aria-label` and `title` ("Name · @username") and the `tooltip` Stimulus controller.

```twig
<twig:UserAvatar :user="comment.author" />
<strong>{{ user_display_name(comment.author.displayName, comment.author.username) }}</strong>

<twig:UserAvatar :userId="activity.actorId" :displayName="activity.actorDisplayName" :username="activity.actorUsername" size="sm" />
```

### User links (`users.link`)

For a `User` entity, prefer the macro `users.link()` in `@Shared/_macros/users.html.twig` over a hand-written avatar and name (#1240). It prints the name through `user_display_name()`, adds `title="@username"` when the visible name differs from the username, and links to the profile `/explore/user/{username}` (#1353). Build profile links from the username: the profile lookup ignores the case and redirects to the canonical spelling. Users have no public ID since v0.4-beta; the old UUID profile URLs answer 404 (#1424).

| Option | Default | Notes |
|--------|---------|-------|
| `empty` | `—` | Text when the user is `null` |
| `requireParticipant` | `false` | Link only for viewers with `ROLE_PARTICIPANT` |
| `target` | `_top` | So DataTable rows and Turbo Frames navigate the full page |
| `avatar` | `false` | `inline`, `xs` or `sm` adds a decorative `UserAvatar` before the name |

Sizes: `inline` in running text (bylines, owner lines, "Created by"), where a fixed size would grow the line; `xs` and `sm` in table cells and lists. Icons in the same line as an inline avatar get the class `icon-text` (`assets/styles/app.css`), which centres them on the text like the avatar.

```twig
{% import '@Shared/_macros/users.html.twig' as users %}
{{ 'label.created_by'|trans({}, 'messages') }} <strong>{{ users.link(hospital.createdBy, {avatar: 'inline'}) }}</strong>
```

## DataTable

Declarative table card for entity and catalog lists (Explore, Import, Users). It renders Tabler `.card` chrome itself and does **not** wrap `<twig:Card>`. Pass `columns` plus `rows` (or a `paginator`) and the component draws headers, cells, empty state, and the footer.

Statistics rankings use [`Statistics:RankingTable`](../04-features/statistics/ranking-table.md) (#627). Top Lists and Insights directories already render that component. `DataTable` stays the entity and catalog list: it owns the card, property-based columns, and a fixed page-size footer (`25/50/100`). Do not migrate Top Lists onto `DataTable`.

These views are not DataTable consumers:

- Top Lists
- Insights directories
- matrices
- heatmaps
- the Analysis Explorer results table (`analysis_explorer/_results_table.html.twig`)

Matrices, heatmaps, and the Analysis Explorer results table stay on their own page markup. They sit outside `RankingTable` as well.

Without `columns`, the `content` block is the escape hatch for Admin Import Rejects only. Pagination still uses the DataTable footer when a paginator has rows.

Not a Live Component: sort, page size, and page links are GET URLs so list state stays shareable.

The optional `title` is a heading. Its level is `headingLevel`, see [Heading level](#heading-level).

### Search field

The list's search field goes into the `search` block. It is shown at the start of the table header, with sorting and
columns on its right, at every width (#954). It does not go into the page header. On phones sorting and columns show
only their icons (their names stay as `aria-label` and tooltip), so they stay beside the search field.

When a Turbo frame around the table reloads on each search, the reload would replace the field and lose focus and
characters typed in the meantime. Keep the form with `data-turbo-permanent` and an `id`, and add the
`data-table-search` Stimulus controller with the input as its `input` target. The controller submits the form again
when the user typed on during a request, and takes the search from the response when something else changed it.

```twig
<twig:block name="search">
    <form id="import-search" method="GET" action="{{ path('app_import_index') }}"
          data-controller="autosubmit query-state data-table-search" data-turbo-permanent
          data-query-state-omit-value="{{ ['search']|json_encode }}" data-turbo-frame="import-list">
        <input type="search" name="search" class="form-control" data-data-table-search-target="input"
               data-action="autosubmit#debouncedSubmit" …>
    </form>
</twig:block>
```

`@Shared/components/data_table/_search_form.html.twig` renders this form with the query hidden fields and the
search icon; pass `form_id`, `action` and `frame`. The tool entry pages of #1402 use it.

### Rows computed in PHP

Some tables show a few dozen rows that are computed in PHP and cannot be sorted in SQL, for example one row per
hospital with the counts of a tool (#1402). Pass the rows as arrays to `PaginatorInterface::query($rows)` and
search and sort them with `App\Shared\UI\Twig\DataTable\DataTableArrayRows::apply()`. The method takes the allowed sort keys
from the columns class, falls back to the default for any other key, sorts empty values last and breaks ties by
`name` and `id`. Lists from the database keep searching and sorting in their query.

### Column config

`property + label + type + options`. Types: `text`, `number`, `datetime`, `link`, `user`, `badge`, `boolean`, `actions`, `custom` (`cellTemplate` with `row` / `column` / `context`).

`user` renders [`users.link()`](#useravatar) with an `xs` avatar before the name, in the table and in the card layout (#1666).

`boolean` cells add a visually hidden "Yes" or "No" after the icon. An `actions` column without `actionLabel` shows an eye icon with a visually hidden name: *Show details*, or *Show details of {name}* with the row value at `actionNameProperty` (#3001).

`rowLink` makes the whole row open the record (#3034, used by the lists of allocations and MCI cases). The cell template marks the title link with the class `data-table-title-link`; CSS extends this link over the row, or over the card on phones. Other links, buttons and inputs, and elements with a `title`, stay above it. Text in such a row can hardly be selected with the mouse.

`rowActions` adds a fixed last column with the actions of a row (#3034). Each entry is a `DataTableRowAction` or an array with its parameter names:

| Key | Meaning |
|---|---|
| `key`, `label`, `labelDomain`, `icon` | Identifier (`data-testid="data-table-row-action-{key}"`), translation key and domain, Tabler icon. The icon is required, because a narrow table shows only the icon of the primary action. |
| `primary` | The action is a button. At most one per table; the others stand in the "more" menu. |
| `route`, `routeParams`, `query` | Target: `routeParams` maps route parameters to row properties, `query` adds the same values to every row. Without a value for a route parameter the row does not show the action. |
| `visibleProperty` | Row property that must be truthy for the row to show the action, for example the result of a voter. The target checks the permission again. |

`rowNameProperty` names the row property with the name of the record. It completes the accessible names, for example *Review: Chest pain*. Below 992 px table width (container query) and in cards, the primary action shows only its icon. A row without any action keeps an empty cell. Every action is a link: an action that changes data leads to a page or a confirmation. The column is not part of the column picker and is not printed. Do not combine `rowActions` with an `actions` column or `mobileAction`.

Available vs visible columns: each column has a stable `key` and `visible` (default
true). Set `columnVisibilityEnabled` on the table and `configurable: true` on the
columns a user may toggle. `required: true` keeps an essential column visible.
The selected keys are stored in the comma-separated `columns` query parameter;
the component validates them against its own config and resets pagination while
preserving the remaining query. Existing tables have no picker unless they opt in.

Set `columnOrderingEnabled` to interpret `columnOrder` as the complete
left-to-right list of column keys. Hidden columns remain in this order, so showing
them again restores their previous position. Unknown keys are ignored and columns
missing from an older state are appended in current definition order.

Persisted preferences are a separate opt-in. A registered
`DataTablePreferenceDefinitionInterface` supplies a stable key and current
defaults; the component receives the resolved visible keys, order, page size,
save URL and CSRF token. The Shared preference service stores only those three
presentation values per `(user, table key)`. Explicit `columns`, `columnOrder`,
or `limit` query values override stored defaults for a shareable URL. Page,
filters, search, analysis scope/period and row sorting are never persisted.
The picker saves once after checkbox/order changes. When column visibility is
enabled, the header shows compact outlined button groups: a page-supplied
`toolbar` (for example the events/intervals switch), then sort plus columns in
one group with short labels. Tables with bulk actions show sort and columns as
icons only (tooltip and `aria-label` keep the name), because the selection
actions share the same header row.
Reset in a flyover restores the application defaults for that area, not the last
unsaved or last persisted change: the sort flyover resets sort and page size
(including persisted page size) without touching columns; the column flyover
resets visibility and order without changing page size.
The sort and column flyovers share the same padded header, body, and action
footer. The sort flyover is a GET form for
column, direction, and page size; applying it keeps the rest of the query
(including filters). Clearing the URL drops `sortBy`, `orderBy`, and `limit`.
The column flyover lists `#` position, name, then move buttons.

Only columns the picker lists (`configurable` or `required`) move when the order
changes. Fixed columns, such as an icon column without a label, keep their slot
from the definition.

Sorting is also opt-in per column (`sortable: true`, optionally `sortKey`). The
component renders a sort menu and header `aria-sort` links;
the controller/query must validate the public sort key and perform the actual
database ordering. Add a stable tie-breaker (for example the id) to the
ordering so rows with equal values do not jump between pages.

`emptyValue`, datetime `timezone`, number `format`, and `nowrap` are optional
presentation metadata. Domain-specific formatting remains a `custom` cell.

Badge palettes live in `BadgePalette` (hospital location/tier/size, allocation urgency, import type/status). An entry with `'presentation' => 'property'` is plain text with a level indicator (`level`, 1 to 3) or an icon, without a badge. The `badges.render` and `import_status` macros use the same source.

```twig
<twig:DataTable
    :paginator="paginator"
    :paginationRoute="pagination_route"
    :sortBy="sortBy"
    :orderBy="orderBy"
    :columns="catalog_list_columns('app_explore_state_show')"
/>
```

Catalog clones can use `catalog_list_columns(showRoute, extraColumns)`. Custom cells for composed markup (indication blocks, user roles) stay as `type: custom`.

#### Lists with a column picker

Not every list gets a picker (#756). A list qualifies when it has several
meaningful attributes, users compare rows, and different users want different
columns. Simple name lists, navigation lists and tables whose order carries
meaning stay as they are.

| List | Preference key | Optional columns | Sort keys |
|---|---|---|---|
| Explore hospitals | `explore.hospitals` | beds, postal code, city, participating since | all columns |
| Explore indications, raw tab | `explore.indications.raw` | occurrences (only for reviewers and administrators), reviewed at/by, first matched at, created at | all but target and reviewer |
| Explore indications, normalized tab | `explore.indications.normalized` | note, groups, raw indications, occurrences (only for reviewers and administrators) | code, name, raw count, occurrences, last change |
| Explore allocations | `explore.allocations` | gender, transport type, speciality, department, assignment, occasion, secondary transport | arrival time and age only (keyset pagination) |
| Imports | `import.list` | row counts, file size, run time, run count, export period | all but last changed by |
| Closure analytics: units, events, intervals, recurring profiles | `statistics.closure_analytics.*` | see the column classes | see the column classes |

Without a picker on purpose: the simple catalogs (departments, specialities,
assignments, occasions, infections, secondary transports, states, dispatch
areas, indication groups), MCI cases, the user directory, the review worklist
(sorting only), Admin Import Rejects, and every `RankingTable`, matrix and
Analysis Explorer table. For the optional mobile card view see
[Mobile card layout](#mobile-card-layout).

Keep the columns in a PHP class next to the list (`HospitalListColumns`,
`IndicationRawListColumns`, `IndicationNormalizedListColumns` and
`AllocationListColumns` in Allocation, `ImportListColumns` in Import,
`Closure*TableColumns` in Statistics) instead of inline Twig. The
class implements `DataTablePreferenceDefinitionInterface`, builds its schema with
`DataTablePreferenceSchema::fromColumns()`, and owns the public `SORT_KEYS` that
the query DTO's `Assert\Choice` uses. The controller resolves the saved state
with `DataTablePreferenceQueryState::fromRequest()` and
`DataTablePreferenceService::resolve()`. `DataTableColumns` (Shared) builds the
usual configurable, sortable and last-change columns.

Optional columns that count or join other data (indication occurrences, raw
counts, groups, allocation speciality/department/assignment/occasion) are read
for the ids of the current page only, and only when the column is visible. The
indication list passes them to the cells through `cellContext`
(`ListIndicationController`); the allocation list merges them into its rows
after the keyset query (`ListAllocationsQuery`). To sort by such a count, add the
count as a hidden select only for that sort key. Count each indexed column in a
separate subquery and combine them with the DQL function `ADD_SUBQUERIES(...)`:
one count with `OR` cannot use an index-only scan and took about ten times
longer on the demo database (3.6 s instead of 0.35 s for the raw indications).

#### Keeping the view while filtering

Filtering, searching, and resetting filters must not drop sort, page size, or
column state. Search, filter drawer, and reset links usually sit outside the
list's Turbo frame, so their server-rendered state goes stale once the frame
advances the URL. Use the shared pieces, which pair server-rendered fields with
the `query-state` Stimulus controller that refreshes them from the current URL:

- `FilterDrawer keepViewState` keeps `sortBy`, `orderBy`, `limit`, `columns`,
  and `columnOrder` on Apply and in its reset link.
- `FilterDrawerTrigger keepViewState` does the same for the clear button.
- A search form adds `data-controller="autosubmit query-state"`,
  `data-query-state-omit-value` with its own field, and includes
  `@Shared/components/data_table/_query_hidden_fields.html.twig` with
  `{omit: ['search']}`.
- Reset links rendered on the server use `path(route, data_table_view_query())`.

### Bulk actions

Opt-in row selection for actions on several rows. Set `bulkActions` (list of `DataTableBulkAction`), `bulkFormAction` and `bulkCsrfToken`; selection is off while one of them is missing.

- A checkbox column comes first, with a header checkbox for all rows of the current page. `bulkIdProperty` (default `id`) is posted as `ids[]`; rows whose `bulkSelectableProperty` is falsy get no checkbox.
- While rows are selected, the card header shows the count and *Clear selection* on the left, and the actions on the right next to the sort and column icons (same gap as between the other buttons). The header is always rendered for bulk tables and keeps its height, so the rows do not move when the first one is selected. On narrow screens the header wraps and grows. All checkboxes and buttons belong to one POST form (`<bulkId>-form`) that sends `ids[]`, `bulk_action` and `_token`.
- An action with `confirmTitleOne` / `confirmTitleOther` opens a dialog first. Its question names the current count ("Really delete these 7 imports?"); `%count%` in `confirmTitleOther` is replaced on the client. Give the action an explicit `confirmVariant` (`danger` for destructive actions).
- The selection only covers the current page. Paging, sorting or filtering reloads the page and clears it.
- Server side, read the ids with `App\Shared\UI\Http\BulkSelection::ids($request)` (at most 100, invalid values dropped) and check every id again: the page state is not trusted.
- The Stimulus controller is `bulk-selection`; the notification inbox uses it as well.

```twig
<twig:DataTable
    :paginator="paginator"
    :columns="columns"
    :bulkActions="bulkActions"
    :bulkFormAction="path('app_example_bulk')"
    :bulkCsrfToken="csrf_token('example_bulk')"
/>
```

### Mobile card layout

Opt-in layout for narrow tables (#692): when the table is narrower than its breakpoint, each row becomes a card with labelled values; otherwise the regular table stays. Tables without the option keep horizontal scrolling and unchanged markup.

```twig
<twig:DataTable
    :paginator="paginator"
    :columns="importColumns"
    mobileLayout="cards"
    mobilePrimaryColumn="name"
    mobileBreakpoint="lg"
/>
```

- `mobileLayout`: `scroll` (default) or `cards` (`DataTableMobileLayout`); other values throw.
- `mobileBreakpoint`: `sm` (576 px), `md` (768 px, default) or `lg` (992 px) (`DataTableMobileBreakpoint`); other values throw. It is a **container query on the table's own width**, not a media query on the viewport: a table in a narrow column or a split view switches earlier, a full-width table on a tablet later. Choose it by content: the table should switch where it would otherwise need horizontal scrolling. The import list with its default columns needs about 1,060 px, so an iPad mini in portrait (744 px viewport, 726 px table) correctly shows cards; tables with few short columns can use `sm`.
- `mobilePrimaryColumn`: column key shown as the card title, without a label. When the user hides that column, the card has no title and every value is a label/value pair.
- `mobileTitleColumns`: further column keys shown inside the title box, below the title, right-aligned and without a label (for example the urgency badge under the indication).
- `mobileColumnOrder`: column keys that come first in the card, right below the title; the other fields keep the table order (CSS `order`, no effect in the table).
- Column option `mobileLabel: false` drops a cell's card label when the cell labels its parts itself: wrap each part in `.data-table-cell__pair` with a `.data-table-cell__label` (shown in cards only), as `@Allocation/allocations/_cell_timestamps.html.twig` does.
- `.data-table-cell__card-only` marks part of a value that only the card layout shows. Mark it `aria-hidden` when the visible part already carries the accessible name. User references show avatar and name in both layouts (#1666), so they do not need it.
- One markup for all widths, switched by CSS only (`.data-table-cards` in `assets/styles/app.css`, Tabler variables, so light and dark mode follow the theme). Container query conditions cannot use CSS variables, so the CSS has one `@container` block per breakpoint; keep the three blocks identical apart from the width. Labels are real elements rendered in Twig from the same translated column labels as the headers, inside the same loop over the visible columns, so hidden and reordered columns stay correct.
- Accessibility: the table gets explicit `role` attributes, because Safari/VoiceOver drops table semantics when CSS changes the `display` of table elements. `<thead>` is clipped (`.visually-hidden` technique), not removed, so cells keep their column header and `aria-sort`; a header becomes visible while its sort link has keyboard focus. Card labels are `aria-hidden` so screen readers do not announce the column twice.
- Sorting on phones goes through the sort menu, which card tables always show (also without the column picker).
- Bulk selection: the row checkbox sits top right in the card, a selected card is outlined, and *Select all rows on this page* stays visible above the cards.
- No label for the title and for action columns. Columns with an empty header label (an icon column) get no label either, unless they set `mobileLabel` (translation key, same `labelDomain`): it labels the value in cards only, the table header stays empty. Long values and badges wrap; `nowrap`, `align: end` and centred cell content only apply to the table layout.
- Card header row: title, then the row checkbox (bulk tables), then a "more" button (`tabler:dots-vertical`) with every row action. When the only row action is a single `actions` column (a detail link), the card shows a full-width link *View details* (or the column's `actionLabel`) at its end instead of the menu. `actions` columns become a *Show details* item (or their `actionLabel`); custom columns join the menu with `mobileAction: true` and render their items with `mobileMenuTemplate` (`dropdown-item` markup; without it the cell content is shown as menu text). In the table layout the inline buttons stay and the menu is hidden.
- Highlighted rows: a row class that colours its cells in the table (for example `allocation-row-department-closed`) should also set `--data-table-row-highlight`; cards then colour only the title box (title and `mobileTitleColumns`), not the whole card.
- The empty state is a plain row (`data-table-row--empty`), not a card.
- Filtering, pagination, page size, column preferences and exports do not change: the option only adds classes, roles and labels to the rendered table.

Limitations: declarative tables only (ignored with the `content` block). Not meant for matrices, grouped headers, comparison tables or `RankingTable`; enable it per table, never globally. Enabled on (title, breakpoint):

| List | Title | Breakpoint |
|---|---|---|
| Imports (`/import`) | name | `lg` |
| Explore allocations | indication (link) + urgency (title box); then hospital, age, times | `lg` |
| Explore hospitals | name (participation icon labelled with `mobileLabel`) | `lg` |
| Explore indications, raw tab | name | `lg` |
| Explore indications, normalized tab | name | `md` |
| Indication review worklist | name (link), review action (`rowActions`) | `md` |
| Explore MCI cases | case title (link); then hospital, times | `md` |
| Explore users | username | `md` |
| Explore dispatch areas, specialities | name | `md` |
| Explore departments, assignments, indication groups, infections, secondary transports, occasions, states | name | `sm` |
| Closure analytics: events and intervals | event | `lg` |
| Closure analytics: recurring profiles | configuration (link) | `lg` |
| Closure analytics: closure units, profile composition | name / speciality | `lg` |
| Closure analytics: assignments of an event | start | `sm` |

Closure events (about 1,140 px) and recurring profiles (about 1,570 px) are wider than `lg`; between 992 px and their width they still scroll. A wider breakpoint was considered and left out on purpose.

### Withheld rows

`withheld: true` keeps the title and replaces the rows with a table-shaped [`Placeholder`](#placeholder) with one column per visible column. Toolbar, bulk selection, sort and column menus and the footer are not rendered, so no export or count leaks the withheld rows (#1856).

### Footer

Left: page-size 25/50/100, then the result range (`#result-count`) to its right. Right: offset page numbers or cursor previous/next. Hidden when there are no rows; an invisible `#result-count` remains so Turbo can update the page-header copy. Offset vs cursor is detected from the paginator type: any `Symfony\UX\Pagination\CursorPaginationInterface` (the UX `CursorPagination` or the hand-written `CursorPaginator`) gets previous/next links, every other `PaginationInterface` gets page numbers through `ux_pagination`. DataTable builds the previous/next URLs itself from `getPreviousCursor()` / `getNextCursor()` so they keep the table's route, filters, sort and page size; the query parameter is `cursorParam` (default `cursor`). The result range shows the count when the paginator offers a `resultCount` (`ResultCount`: exact, or "more than" for a lower bound), otherwise a generic line.

List pages also show the same range in the PageHeader `context` slot (`#page-result-count`). The `result-count-mirror` Stimulus controller copies `#result-count` into the header after `turbo:frame-load`.

Which pagination a list should use is described in [pagination.md](pagination.md).

`pagination.results` and `pagination.sortArrow` stay for page-size menus and sort indicators. Numbered page links render through `ux_pagination`. `Card` does not paginate.

## EmptyState

Tabler `.empty` block: `icon`, `title`, `description`, and an `actions` slot. The component stays presentational. Pages choose the copy and the links. Extra HTML attributes (`class`, `data-test`) merge onto the root `.empty` (#1402).

Distinguish three reasons when a list or report has no rows:

- **Filtered.** Search or filters are active. Primary action resets them with the list's existing reset URL. Shared copy: `empty.filtered.*`.
- **First use.** Nothing has been imported or created, and no filter is active. Offer the next existing action only when the user is allowed to take it. Import links require `HospitalPermission::Import` (`canImport` from the controller).
- **Association.** The account is not linked to a hospital or user. Explain that, and link only to an action that already exists (dashboard onboarding, add access grant).

`DataTable` renders `EmptyState` for an empty declarative table. Pass `emptyTitle`, `emptyDescription`, and `emptyIcon`. Forward buttons through the `empty_actions` block. Without `emptyTitle` the table shows the neutral texts `empty.catalog.*`; with an own title and no `emptyDescription` it shows no description. The table does not know whether a search or filter is active, so the page chooses the text and the buttons. Links that leave a surrounding `<turbo-frame>` need `target="_top"`. Reset links that stay on the same list should remain inside the frame. Search terms that already appear in `ActiveFilters` do not get a second search alert.

```twig
<twig:DataTable
    emptyTitle="{{ 'empty.import.initial.title'|trans({}, 'import') }}"
    emptyDescription="{{ 'empty.import.initial.description'|trans({}, 'import') }}"
    emptyIcon="tabler:database-import"
>
    <twig:block name="empty_actions">
        <a class="btn btn-primary" href="{{ path('app_import_new') }}" target="_top">{{ 'empty.import.initial.cta'|trans({}, 'import') }}</a>
    </twig:block>
</twig:DataTable>
```

Statistics reports and the Analysis Explorer split "no source data" from "this scope or period is empty" and from extra filters. An import button appears only for the first of those, and only with import permission.

## ReviewActionBar and ReviewSkipLink

Shared controls of the review pages (#1402): the indication review, the ED match review and the ED match
validation. The decisions themselves (labels, styles, form buttons) stay with each tool.

`ReviewActionBar` is the card below a review page: on the left "Skip" (`skipUrl`, the tool's label `skipLabel`
such as "Skip" or "Leave open", optional `skipTestId`), which saves nothing and opens the next open item; on the
right the default block with the decisions, with a gap that also applies when the row wraps. There is no "Cancel":
the breadcrumbs lead back to the list, and the page header carries no skip button.
Put the decisions in a fixed order and style on every review page: on the far right the approving decision as
`btn-success`, left of it the rejecting ones as `btn-outline-danger`, and leftmost the one that decides nothing
("unclear", "ignore") as `btn-outline-secondary`. The style does not change with the stored decision. The optional
`help` block holds short notes on what the decisions do; it renders below the buttons in small grey text and is
left out when empty. On phones the buttons stack at full width with the main decision on top and "Skip" below them.
Extra attributes (`id`, `data-test`) merge onto the root `.card`.

`ReviewSkipLink` is the skip link the bar renders (a button link with the label followed by the skip icon); pages
do not use it directly.

```twig
<twig:ReviewActionBar :skipUrl="skip_url" :skipLabel="'encounter.review.action.leave_open'|trans({}, 'encounter')" skipTestId="encounter-review-leave-open" data-test="encounter-review-actions">
    {{ form_widget(form.reject, {…}) }}
    {{ form_widget(form.confirm, {…}) }}
    <twig:block name="help">
        <p class="mb-0">{{ 'encounter.validation.item.decision_note_pair'|trans({}, 'encounter') }}</p>
    </twig:block>
</twig:ReviewActionBar>
```

Inside the default block `_self` is the component's template; import the page's macros by name
(`{% import '@Allocation/indications/review_raw.html.twig' as review %}`).

## LazyFrame

A block of a page that loads in its own request after the page has rendered (#1012): a lazy Turbo Frame
(`loading="lazy"`) with a loading placeholder and an error state. Use it for blocks whose calculation is expensive
(statistics that read many rows), so the page shell, the filters and cheap figures render at once, a slow block
delays only itself, and a failing block shows a notice instead of a 500 for the whole page. Each frame request has
its own time and memory budget and its own trace in Sentry.

| Property | Default | Notes |
|----------|---------|--------|
| `id` | — | Frame id; the response of `src` must render a `<turbo-frame>` with the same id |
| `src` | — | Frame URL; pass the query of the page (`generateUrl(route, request.query.all)`) |
| `target` | `_top` | Where links inside the frame navigate; `_top` keeps sort, page and filter links on the page URL. `null` navigates inside the frame |

The slot is the placeholder shown while the block loads (a skeleton with the same titles as the block, `aria-busy`).
Extra attributes (`class`, `data-testid`) go onto the frame. When the request fails or its response has no frame with
the id (an error page), `lazy-frame_controller` replaces the placeholder with a warning (`label.lazy_frame.failed`,
domain `shared`).

Rules for the frame action:

- **Same checks as the page.** The frame URL carries the full filter and scope query; the action resolves the filter
  with the same value resolver, runs the same scope redirect and builds the same criteria as the page, so a frame
  URL changed by hand gets no data the page would not show.
- **Links lead to the page.** With `target="_top"` links leave the frame; build them for the page route, not for the
  current (frame) route: `DataTable` takes `paginationRoute`, a return URL is the page URL.
- **No session lock while it calculates.** The frames of a page run in parallel for the same user, and the file
  session handler locks the session for the whole request. `LazyFrameSessionReleaseListener` (`Shared`) therefore
  saves the session of every GET request with the `Turbo-Frame` header before the controller runs (#2589, #2593).
  The action may still read and write the session (a CSRF token of a form in the frame, a flash message): a write
  opens the session again for a moment and is saved with the response. Do not hold the session open on purpose in a
  frame action.
- **Tests:** request the frame URL as a functional test (permissions, empty state), and the page without its blocks.
  `App\Tests\Statistics\Support\LoadsLazyFrames` loads the frames of a page like a browser, so page tests can keep
  asserting on the whole page.

```twig
<twig:LazyFrame id="stats-closure-analysis" src="{{ analysisFrameUrl }}" class="d-block mt-3">
    {{ include('@Statistics/closure_analytics/_overview_analysis_placeholder.html.twig') }}
</twig:LazyFrame>
```

## Data coverage

Three components show for which part of a period data exists (#3247). The states and their names are in the
[design guidelines](design-guidelines.md#data-coverage-of-a-period), as enum `App\Shared\Application\DataCoverage\CoverageState`.
The components only display. The page decides which state a month has, and who may see it.

`CoverageMonthGrid`: one row per year, one cell per month.

| Property | Default | Notes |
|----------|---------|--------|
| `label` | `''` | Name of the grid for screen readers. Always set it |
| `months` | `[]` | In chronological order: `month` (a date), `state` (`CoverageState`), `description` (translated text for title and screen readers) and optionally `count` |

With `count`, covered months have four shades relative to the busiest month of the grid. Without it they have one tone.

`CoverageLegend`: the legend for a grid or a calendar.

| Property | Default | Notes |
|----------|---------|--------|
| `states` | `[]` | Values of `CoverageState` that the display can show |
| `quantity` | `null` | What the shades count, for example "Allocations". Without it there is no scale |
| `noRecordsLabel` | `null` | Name of `no-records` on this page, for example "No allocations" |

`CoverageGaps`: a table with from, to and duration. It shows the first 10 gaps, the rest behind a toggle.

| Property | Default | Notes |
|----------|---------|--------|
| `gaps` | `[]` | List of `App\Shared\Application\DataCoverage\CoverageGap`, in chronological order |
| `emptyText` | `''` | Text without gaps. It names what was checked |

```twig
<twig:CoverageMonthGrid label="Data coverage: Hospital A" :months="months" />
<twig:CoverageLegend quantity="Allocations" :states="['partial', 'gap', 'in-progress']" />
```

The calendar per day belongs to the import page. It uses the same cells (`.coverage-cell.is-…`).

## Placeholder

Static grey shapes for content that is **withheld**, not loading: for example a comparison with too few contributing hospitals (#1856, rule in #1857). The page keeps its layout and card titles, and the placeholder never contains a value. It does not glow and is not `aria-busy`; the root is `aria-hidden`, so the page must explain the reason in text (statistics: `@Statistics/_comparison_withheld_notice.html.twig`). Loading skeletons keep `placeholder-glow` and `aria-busy`.

| Property | Default | Notes |
|----------|---------|--------|
| `shape` | `chart` | `kpi`, `chart`, `table`, `list` or `map`; unknown values fall back to `chart` |
| `chart` | `bar` | For `shape="chart"`: `bar`, `bar-horizontal`, `line` or `heatmap` |
| `rows` | `5` | Rows of a table or list (1–20), bars of a bar chart (3–12), rows of a heatmap |
| `columns` | `4` | Columns of a table or heatmap (1–12) |
| `size` | `lg` | `lg` or `sm`, the chart height class (`chart-lg`, `chart-sm`) the page uses for the real chart |

`KpiCard`, `DataTable` and [`ChartCard`](#chartcard) have a `withheld` prop that uses it. Other hand-built content uses it directly and must not render values, payloads or lazy frames behind it. The statistics distribution cards (bars with counts) use the shared partial `@Statistics/_distribution_withheld.html.twig`, a list placeholder:

```twig
{% if comparisonWithheld|default(false) %}
    {{ include('@Statistics/_distribution_withheld.html.twig') }}
{% else %}
    … bars …
{% endif %}
```

## ChartCard

A `Card` with one chart (#1876). Normally it renders its content like a `Card`. With `withheld` the title (or `header` block) stays; the chart, the `actions` and `footer` blocks and all root attributes except `id`, `class` and `data-testid` (so `data-controller` and `*-value` payloads) are dropped, and a chart `Placeholder` takes the chart's place.

| Property | Default | Notes |
|----------|---------|--------|
| `title` | `null` | Card title; use the `header` block for a linked title |
| `headingLevel` | `2` | Level of the title, see [Heading level](#heading-level) |
| `withheld` | `false` | Replace the chart with a placeholder |
| `allHidden` | `false` | Every value of the chart is hidden: a blank chart with the visible text "All values hidden", the reason and the block `hiddenActions` replaces the chart and the download; `actions` and `footer` stay |
| `chart` | `bar` | Placeholder shape: `bar`, `bar-horizontal`, `line` or `heatmap`; choose the kind of the real chart |
| `size` | `lg` | Height of the withheld placeholder: `lg` or `sm`, matching the chart size class in the content; with `allHidden` it is always `lg` |
| `rows` / `columns` | `6` / `12` | Bars or heatmap rows, heatmap columns |
| `headerClass` / `bodyClass` | `py-2` / `null` | Passed to `Card` |
| `download` | `false` | Download action in the header: the chart as a PNG (#2356); never on a withheld card |
| `downloadTitle` | `title` | Title in the image; set it when the card uses the `header` block |
| `downloadContext` | page context | Context line in the image; defaults to the scope and period of the page's analysis context |

Blocks: `header`, `actions`, `content` (default), `footer`, `hiddenActions`. With `allHidden`, `hiddenActions` holds the buttons that lead to a selection with values (#3090). Statistics pages include `@Statistics/_hidden_chart_actions.html.twig` there: it resets active filters and opens the choice of period and scope. When several charts of a page are hidden, only the first one shows its buttons (`assets/styles/charts.css`). Inside these blocks `this` is the inner `Card`, and the props of `Card` and `ChartCard` (`title`, `size`, `chart`, `rows`, …) shadow outer variables of the same name. Resolve component methods and rename such variables before the tag (`{% set url = this.explorerUrl %}`).

**Download as PNG** (#2356). With `download`, the card gets the `chart-download` controller and an icon button
(`data-testid="chart-card-download"`) after its own actions, or after a custom `header`. The button exports the chart the
page's controller drew inside the card, so that controller registers every chart it renders:
`registerExportableChart(element, chart)` from `assets/lib/chart-export-registry.js`. The button stays hidden until a
chart is registered in the card, so a chart without data offers no download; a controller that destroys a chart
without drawing a new one calls `unregisterExportableChart(element)`. The image comes from
`assets/lib/chart-png-export.js`, which the Analysis Explorer uses too:

- always light, whatever the page theme: the data colours of `chart-colors.js` switch to their light values, ApexCharts
  draws axis text and grid with its light defaults;
- the title, and a context line with the page's scope and period (`data-chart-export-context` of
  `Statistics:AnalysisContext`, or `downloadContext`) and the export date ("Created on 9 Dec 2026", in the page's
  language);
- twice the size on screen; file name from title and context plus the date, German umlauts as `ae`, `oe`, `ue`, `ss`.

The image holds only what the chart on the page holds: it is built from the rendered chart's options and series.
Maps are not exported.

Comparison pages (Benchmarking, Insights compare) pass `downloadContext` with both sides
(`stats.benchmark.export_context`, "A vs. B"). Markup that is not a `ChartCard` uses the macros in
`@Shared/_macros/chart_download.html.twig`, which `ChartCard` uses for its button too: `attributes(title, context)` on
the element around the chart, `button()` inside it. That covers plain `card` markup with its own header (closure
analytics, closed departments) and cards with several charts, where each chart gets its own download (the bed box plots
of the hospital population, the closure profile courses). Inside a Twig component's content, such as `<twig:Card>`,
import the macros within the content: the block does not see the template's imports.

A page-level chart controller with one payload for several cards (for example `indication-dashboard-charts`) stays on its wrapper; the wrapper must leave out `data-controller` and the payload when the comparison is withheld, as `@Statistics/dashboard/_overview_content.html.twig` does:

```twig
<twig:ChartCard chart="line" :withheld="comparisonWithheld" data-testid="stats-overview-time-series">
    <twig:block name="header">…linked title…</twig:block>
    <div class="chart-lg" data-indication-dashboard-charts-target="timeSeriesChart"></div>
</twig:ChartCard>
```

## Navigation:Primary, Navigation:Sidebar and Navigation:Footer

Render the top navbar entries, the contextual sidebar and the footer link columns from the navigation tree
([ADR 035](../02-architecture/decisions/035-navigation-tree-and-contextual-sidebar.md)). Both are plain
server-rendered components without props of their own; entries, order, permissions and the active area
come from `NavigationBuilder` and the providers tagged `shared.navigation`
([extension points](../02-architecture/extension-points.md#navigation-tree)). To add or move an entry,
change a provider, not the templates.

| Component | Used in | Output |
|---|---|---|
| `<twig:Navigation:Primary />` | `@Shared/_embeds/header.html.twig` | `<li class="nav-item">` per entry of the primary menu, `data-testid="nav-{id}"`, `active` and `aria-current="page"` on the current area; optional prop `area` (`statistics`, `explore`) for pages whose route has no entry |
| `<twig:Navigation:Sidebar menu="statistics" />`, `menu="explore"` | `header_after` block of every statistics and explore page | Tabler vertical navbar with groups, nested groups (Bootstrap `collapse`), fold toggle (Stimulus `site-sidebar`), the search field that filters the tree (`/` focuses it; rules in ADR 035, filter in `assets/lib/navigation-filter.js`) and the mobile bar; test ids `sidebar-{menu}`, `sidebar-group-{id}`, `sidebar-entry-{id}`, `sidebar-fold-toggle`, `sidebar-search`, `sidebar-search-empty`; CSS in `assets/styles/navigation.css` |
| `<twig:Navigation:Footer />` | `@Shared/_includes/footer.html.twig` | one column per footer group with links (`data-testid="footer-nav-column-{group}"`, links `footer-nav-{id}`); empty columns are omitted |

## Related

- [frontend.md](frontend.md) — Asset Mapper, Stimulus, Live Components
- [ranking-table.md](../04-features/statistics/ranking-table.md) — statistics rankings, separate from DataTable
- [translations.md](translations.md) — UI string domains
