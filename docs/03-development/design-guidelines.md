# Design guidelines

**Audience:** Everyone who changes the user interface of the core application or of a plugin.

This document is the only binding source for design decisions. It says **when** and **why** to use a pattern.
[twig-components.md](twig-components.md) says **how** to call a component, [frontend.md](frontend.md) covers assets, icons,
small screens and print. [domain-colours.md](domain-colours.md) lists the colours with a fixed clinical meaning. The
[UI review checklist](ui-review-checklist.md) turns the rules into review questions.

The foundation is [Tabler](https://docs.tabler.io/ui) on [Bootstrap](https://getbootstrap.com/docs/5.3/). This document
adds decisions where Tabler offers several ways. It does not add a second styling system.

Use the guidelines while you plan a page, not only to check it afterwards. Start with [Planning a page](#planning-a-page).

### Existing pages

- New and changed parts of a page MUST follow the MUST rules and SHOULD follow the SHOULD rules.
- A small change does not oblige anyone to migrate the rest of the page. Existing deviations are corrected in issues of their own (label `area: ui`), not in passing.
- An existing deviation MUST NOT be used as the reason for a new one. This also holds for the [reference pages](#page-structure): where a reference page is not migrated yet, the guidelines apply and not the page.

Administration pages built with EasyAdmin keep the EasyAdmin look. The rules on colour meaning, numbers, wording, actions
and accessibility apply there too.

## Key words

MUST, SHOULD and MAY are used as defined in [Key words in rules](../README.md#key-words-in-rules) (BCP 14).

MUST is used for statistical integrity, privacy, access, accessibility and basic technical conventions. Design conventions
use SHOULD. A table that assigns a pattern to a case states SHOULD rules, unless the text names MUST. All other sentences
without a key word explain.

## Principles

### 1. Clarity over decoration

- **Why:** Users read figures and decide with them. Every colour, icon or shadow without a meaning competes with the data.
- **Rules:** Colour SHOULD have a meaning from [Colour](#colour). An icon SHOULD support a label or replace a well-known one.
- **Good:** the headers of the statistics pages: title, one description line, scope and period.
- **Bad:** hospital size "Small" as a solid green badge and care level "Full" as a solid red badge. The colours look like a rating.
- **Exception:** the public home page and content pages MAY use images and larger type.
- **Met when:** you can name the meaning of every colour on the page.

### 2. Consistency over individuality

- **Why:** Users who learned one page can use the next one.
- **Rules:** The same function SHOULD have the same component, name, position and colour on comparable pages.
- **Good:** `PageHeader` with breadcrumbs, title and actions on 113 places.
- **Bad:** four designs for "tile that leads to a section" (Explore, Tools, Reports, dashboard).
- **Exception:** a different information density, for example a review worklist, MAY justify a variant. The variant MUST be documented.
- **Met when:** a comparable page exists and the new page matches it.

### 3. Structure through hierarchy

- **Why:** Users scan. Size, position and spacing must show what is important and what belongs together.
- **Rules:** A page MUST have one page title. It SHOULD have one primary action per decision. Related elements SHOULD be closer to each other than to other groups.
- **Good:** the import list: title, filters, one primary action, table.
- **Bad:** "End comparison" as a red outlined button next to neutral header actions.
- **Exception:** a form with independent sections MAY have one submit button per section, as in the settings.
- **Met when:** title, main content and main action are clear in a small screenshot.

### 4. Data integrity over aesthetics

- **Why:** The application serves research. A clean picture that misleads is an error.
- **Rules:** Missing, zero and withheld MUST look different. The population of a figure MUST be clear from the page, unless it may not be published. See [Figures and charts](#figures-and-charts).
- **Good:** the encounter analysis shows "110 of 320 visits" below "34.4 %" and `n` next to a median in the process time table.
- **Bad:** a chart with an axis from 0 to 6 although the selection contains no case.
- **Exception:** none.
- **Met when:** a reader can state population, period and unit of each figure without leaving the page.

### 5. Complexity on demand

- **Why:** Most visits need the default view. Details must be reachable, but not in the way.
- **Rules:** Rare options SHOULD go into the filter drawer, a "more" menu or a detail page. Information that is needed to read a figure correctly MUST stay visible, as far as it may be shown.
- **Good:** the filter drawer with collapsed groups. Active filters stay visible on the page.
- **Bad:** a limitation of the data that only appears in a tooltip.
- **Exception:** expert tools such as the Analysis Explorer MAY show more options at once.
- **Met when:** the default view answers the main question of the page.

### 6. Predictability and continuity

- **Why:** An analysis is a chain of steps. Losing the scope, the period or the position in a list breaks it.
- **Rules:** Scope, period and filters MUST survive a change of the analysis. Links back to a list SHOULD keep its filters and sorting.
- **Good:** the statistics side navigation carries `scope` and `period`.
- **Bad:** the breadcrumb of an allocation leads to the unfiltered list.
- **Exception:** a page that cannot apply a filter MUST say so. An invalid filter value, or a filter the user may not use, is different: it is left out without a notice ([rules](../04-features/statistics/statistics-filter-and-scope.md)), and MUST NOT appear as an active filter.
- **Met when:** the [flow questions](ui-review-checklist.md#flows) are answered with yes.

### 7. Reuse before reinvention

- **Why:** A rule in one component is applied everywhere. A rule in 300 templates is not.
- **Rules:** Check in this order: shared Twig component, Tabler pattern, Bootstrap utility, own CSS. Own CSS SHOULD be the last choice.
- **Good:** `KpiCard` builds on `Card`.
- **Bad:** eight templates that each write the "label, count, share, bar" row.
- **Exception:** a single use does not need a component.
- **Met when:** the pull request names the reference page or component it follows.

If no rule fits, the principles MUST be used for the decision. When they conflict, principle 4 comes first, then 1, 3 and 2. Privacy
and access rules come before all of them. Mention the gap in the pull request. If the same gap appears a second time, propose a rule for this document.

## Planning a page

For a new or substantially changed page, these questions MUST be answered in the plan, before a template is written:

1. **Task:** Which question does the page answer, and for whom? One sentence.
2. **Order:** What must a user see first, second, and only on demand?
3. **Reference:** Which [reference page](#page-structure) has the same type?
4. **Components:** Which shared components carry the content?
5. **Interaction:** What can the user change, and where do comparable pages place it?
6. **States:** What does the page show while loading, without data, with incomplete data, with withheld data and after an error?

A figure or a function is not shown because it exists. It SHOULD help to answer the question of the page. Prominent
places SHOULD belong to the main question. Other content SHOULD go further down, into a detail page or a drawer.

A statistics page usually tells its content in this order: population and period, key figures, main chart, breakdowns,
method. Each part answers the question that the part before raises.

## Layout

### Page structure

Pages of the same type SHOULD have this order:

1. Breadcrumbs, except on the start page of an area
2. `PageHeader`: title, one optional description line, actions
3. `SectionNav`, if the page belongs to a group of sibling pages
4. `ActiveFilters`, if filters are set
5. Key figures, if the page has any
6. Main content
7. Method, sources, metadata

- A page MUST have exactly one `h1`, the page title. `PageHeader` provides it. A page that has a reason not to use `PageHeader`, such as the home page, MUST write its own `h1`.
- The name of the application in the navigation bar MUST NOT be a heading.
- The page content MUST be inside one `<main>` element. A skip link for
  screen readers MUST lead to it. The link is never visible and not a tab stop.

The base layout provides `<main>` and the skip link, so a page MUST NOT add its own `<main>`.

Reference pages show the structure of a page type. They still have deviations that the open issues correct:

| Page type | Reference | Route |
|---|---|---|
| Overview with key figures | Encounter analysis | `/statistics/encounter-analytics` |
| Analysis with charts | Closure analytics | `/statistics/closure-analytics` |
| List | Imports | `/import` |
| Detail | Hospital | `/explore/hospital/{id}` (content structure) |
| Form | Data extract request | `/requests/data/new` |
| Worklist | Indication review | `/tools/indication-review` |
| Settings | Notification settings | `/settings/notifications` |

### Spacing

Distance shows what belongs together. Use the Bootstrap utilities on the Tabler scale:

| Step | Value | Meaning |
|---|---|---|
| 1 | 0.25 rem | parts of one element |
| 2 | 0.5 rem | elements of one group |
| 3 | 1 rem | groups of the same section |
| 4 | 1.5 rem | sections of a page |
| 5 | 2 rem | large separation, content pages only |

- The distance between groups SHOULD be at least one step larger than the distance inside a group.
- Templates SHOULD NOT contain own pixel or rem values for spacing. Measured geometry (charts, maps, sticky offsets) and widths from data are the exceptions.
- `gap-*` and grid gutters SHOULD be used instead of margins on single children, because they need no exception for the last child.
- Card padding SHOULD stay on the default. `padding="none"` is for flush tables and lists.

### Vertical rhythm

Pages SHOULD use these distances. Most come from Tabler or a component. Then the template SHOULD NOT add anything.

| From | To | Distance | Provided by |
|---|---|---|---|
| Page title | description | 0.25 rem | `PageHeader` |
| Page header | first content | 1.5 rem | `.page-body` |
| Key figures | following analysis | 1 rem, as a part of the same grid | `row row-cards` |
| Card | card in the same section | 1 rem | `row row-cards` |
| Section | next section heading | 1.5 rem | `mt-4` on the heading |
| Section heading | its content | 1 rem | `mb-3` on the heading |
| Section heading | short explanation below it | 0.25 rem, then 1 rem to the content | `mb-1`, `mb-3` |
| Card title | card content | padding of header and body | `Card` |
| Part of a card | next part | 1.5 rem, or 1 rem with `hr` | `mt-4` |
| Label | field | 0.5 rem | `.form-label` |
| Field | help text or error | 0.25 rem | form theme |
| Field | next field | 1 rem | `mb-3` |
| Group of fields | next group | 1.5 rem | `mt-4` on the heading of the group |
| Label | value in a `datagrid` | 0.25 rem | `.datagrid` |
| Value | note on the same value | 0.25 rem | `mt-1` |

A key figure and the chart that explains it belong together, so they SHOULD share one grid. A new question SHOULD start a
new section with a heading and the larger distance:

```twig
<div class="page-body">
    <div class="container-xl">
        <div class="row row-cards">
            {# key figures, then the main chart #}
        </div>

        <h2 class="h3 mt-4 mb-3">{{ 'stats.section.breakdown'|trans({}, 'statistics') }}</h2>
        <div class="row row-cards">
            {# breakdowns #}
        </div>
    </div>
</div>
```

Related cards SHOULD NOT be separated by a heading, a line and a large distance at the same time. One of them is enough.

### Alignment

- Cards, headers and tables of a page SHOULD share their left and right edges.
- Icon and text SHOULD be centred on the line of text. `btn`, `Badge`, `nav-link` and `.icon` do this. Elsewhere use `d-inline-flex align-items-center gap-1`.
- Elements of different size, such as a large figure and its unit, SHOULD be aligned at the baseline (`align-items-baseline`).
- An optical shift SHOULD be corrected in the shared component or stylesheet, not with a margin in one template.

### Surfaces

- A card groups content with one purpose. A card SHOULD NOT contain another card. Inside a card use headings, `hr` or a `list-group`. An interactive tool, for example a preview inside a form, may need it.
- Border and radius SHOULD be the Tabler defaults. Only floating elements SHOULD have a shadow: dropdown, modal, drawer, toast.
- A coloured card stripe (`status`) SHOULD only show a state such as a failed import.
- Text pages and forms with a few fields SHOULD limit their line length (`col-lg-8` or similar).

### Layout stability

- Content that loads later SHOULD reserve its place with a `Placeholder` in the shape of the content.
- An update, for example of a filter, SHOULD keep the scroll position and the size of the cards.
- A message that appears above the content SHOULD NOT move the control the user is working with.

## Typography

### Role and level

The look of a heading and its level are two decisions:

- **The level follows the structure of the document.** It MUST match the position of the heading. Levels MUST NOT be skipped. A level MUST NOT be chosen for its look.
- **The look follows the role.** It SHOULD come from the class in the table. A card title looks the same as `h2` below the page title and as `h3` inside a section.
- A heading that exists only to complete the levels SHOULD NOT be added.

| Role | Look | Level |
|---|---|---|
| Page title | `.page-title` | always `h1` |
| Page title of an editorial page, a help article or a blog post | `.h1` | always `h1` |
| Section heading | `.h3` | `h2` |
| Card title | `.card-title` | `h2` directly below the page title, `h3` inside a section |
| Heading in a card | `.h5` | one below the card title |
| Title of a modal or drawer | `.modal-title`, `.offcanvas-title` | `h2` |
| Body | default | |
| Supporting text | `text-secondary` | |
| Small print | `text-secondary small` | not for information that is needed to read a figure |
| Label above a figure | `.subheader` | no heading |

A heading without a class takes its look from its level.

`Card`, `ChartCard` and `DataTable` write their title with the property `headingLevel` (2, 3 or 4, default 2). It changes
the element only, never the look. Titles of alerts, popovers and menu groups are no headings.

`text-secondary` is the class for supporting text. New code SHOULD NOT use `text-muted` or `text-body-secondary`.

### Long texts

German texts are longer than English ones, and names of hospitals can be very long. Both languages MUST be checked.

- Names, headings, labels and messages SHOULD wrap. Relevant information MUST NOT be lost by cutting it off.
- A text MAY be shortened with an ellipsis if the full text is reachable without a mouse, for example on the linked page. A `title` attribute alone is not enough.
- Flexible columns with text SHOULD have `min-w-0`, and long words `text-break`.
- Numbers with their unit, dates and badges SHOULD NOT wrap (`text-nowrap`). In tables the text column wraps, not the number.
- Narrow tiles SHOULD use soft hyphens or shorter glossary terms, not a smaller font.

## Colour

There are four kinds of colour. Decide first which kind you need:

| Kind | For | Source |
|---|---|---|
| Interface | navigation, actions, selection | Tabler primary and neutral colours |
| Status | success, warning, error, information, rating | table below |
| Domain and category | categories with a fixed clinical colour, or series that must be told apart | [domain-colours.md](domain-colours.md), then the chart palette |
| Quantity | more or less, deviation from a reference | one hue, or a diverging palette |

### Interface and status

| Meaning | Colour | Examples | Not for |
|---|---|---|---|
| Action, selection | primary blue | links, primary button | status |
| Good, done | green | import finished, data quality high | a neutral "yes" |
| Attention | yellow or orange | incomplete data | a neutral category |
| Error, danger | red | failed import, delete | a neutral "no", ending a comparison |
| Information | azure | notes, new features | a category |
| Neutral property | text with a level indicator or a grey icon | hospital size, location, care level | |

### Domain and category

- A category with an entry in [domain-colours.md](domain-colours.md) MUST use this colour if it is shown in colour. Urgency 1, 2 and 3 are red, yellow and green everywhere.
- A component MUST NOT define its own colour for a category.
- Other categories SHOULD be neutral. A chart with several series SHOULD use the chart palette. These colours have no meaning outside the chart.
- In a comparison, side A SHOULD be primary blue and side B grey, in the header, tiles, charts and lists.
- Categories without a value ("Unbekannt") SHOULD be light grey.

### Quantity

- "More or less" MUST use one hue from light to dark (`HEATMAP_COLORS` in `build-analysis-heatmap-options.js`, legend `@Statistics/_heatmap_legend.html.twig`). Red to green would add a rating that the data does not contain.
- A deviation from a reference SHOULD use a diverging palette with a neutral middle (orange for lower, blue for higher; `buildDifferenceHeatmapColorScale()`, legend `@Statistics/_heatmap_difference_legend.html.twig`). Its legend MUST name both directions.

### All colours

- Colour MUST NOT be the only carrier of a meaning. A text, an icon or a pattern carries it too.
- A yes or no property SHOULD be neutral text ("Yes", "No") or a neutral icon. An icon MUST have an accessible name.
- In a list of yes or no properties of one record, what applies SHOULD stand out and what does not apply SHOULD step back: a check mark for "Yes", grey text for "No" (`@Shared/_includes/yes_no_list.html.twig`). Use one sign per line, not an icon, bold text and a word together. A value that was not recorded MUST NOT look like "No".
- A property without a rating SHOULD be plain text, not a badge. A property with an order (care level, hospital size) SHOULD have the level indicator, a property that is not more or less of something (location) MAY have a grey icon. Several grey badges next to each other look the same. Badges are for a status and for clinical categories. Exception: the interquartile range of a median on a `KpiCard`, which marks the figure as a median.
- Badges SHOULD use the light variant (`Badge`, `bg-*-lt`). Solid badges SHOULD be kept for urgency and MTS.
- Text contrast MUST reach 4.5:1, large text and meaningful graphics 3:1, in light and dark mode. A graphic with a lower contrast MUST have the same information as text next to it, or an outline that reaches 3:1.
- CSS SHOULD use Tabler variables (`var(--tblr-…)`). `--bs-*` variables have no effect outside the administration.
- In the comparison tiles, colours MUST follow [directional-indicators.md](../04-features/statistics/directional-indicators.md). This is a product decision.

The names of categories MUST come from the [i18n glossary](../06-reference/glossary-i18n-de.md). The urgency levels are an
exception: their main label SHOULD be the code, SK1 to SK3 in German and SC1 to SC3 in English, because the meaning of the names
differs between federal states. The name is added after the code ("SK1 (Notfallversorgung)") or as a tooltip that screen readers
can read too. Detail pages, filters and export choices show the name after the code; tables, charts and tiles show the code with
the tooltip. The legend of a distribution card lists one entry per line, and no entry wraps.

## Actions

| Role | Markup | Rule |
|---|---|---|
| Primary | `btn btn-primary` | one per decision: page, form section or dialog |
| Secondary | `btn` | all other actions of the same level |
| Cancel | `btn btn-link link-secondary` | before the primary button |
| Destructive, entry | `btn btn-outline-danger` | opens a confirmation |
| Destructive, confirmation | `btn btn-danger` | only in the confirmation |
| Quiet, in tables and cards | `btn btn-action` | icon only, needs an accessible name |
| Small | add `btn-sm` | only in card headers and tables |

- The label SHOULD name the action: "Start import", not "OK" or "Submit".
- Red SHOULD be kept for loss of data or access. Ending a comparison or resetting a filter is secondary.
- Some pages have no primary action, for example an analysis. An action SHOULD NOT be marked as primary only to have one.
- In a form, the actions SHOULD stand below the fields, right-aligned in the card footer, in the order Cancel, then primary. Reset SHOULD stand on the left.
- A button that leads to another page MUST be a link (`<a class="btn">`). A button that changes something MUST be a `<button>` in a form.
- With icon and label, the icon SHOULD come first with `class="icon"`. Tabler sets size and gap, no flex utilities are needed.
- An icon-only button MUST have `aria-label`, and SHOULD have a tooltip.

```twig
{# Do #}
<div class="card-footer d-flex justify-content-end gap-2">
    <a class="btn btn-link link-secondary" href="…">{{ 'action.cancel'|trans({}, 'shared') }}</a>
    <button class="btn btn-primary" type="submit">…</button>
</div>

{# Don't: red for an action without loss #}
<a class="btn btn-outline-danger" href="…">End comparison</a>
```

### Icons

- One icon SHOULD have one meaning. An existing use SHOULD be followed.
- Icons SHOULD have a Tabler size: `icon icon-sm` (1 rem) in small buttons and next to small text, `icon` (1.25 rem) as the default, `avatar` for a tile or a key figure.
- `tabler:external-link` SHOULD only mark links that leave the application or open a new tab.
- Decorative icons MUST have `aria-hidden="true"`.

## Forms and filters

- Every input MUST have a visible label. Exception: a search field whose purpose is clear from its position MAY use `aria-label` instead.
- A placeholder MUST NOT replace the label.
- Help text SHOULD stand below the field, and the error below the help text. Both MUST be connected to the field (`aria-describedby`).
- Error messages MUST name the field and SHOULD say what to do: "Please choose a hospital.", not "This value should not be null."
- After a failed submit the inputs MUST stay, except passwords and files that the browser clears. The focus SHOULD move to the first invalid field.
- Options that change the population SHOULD be in the `FilterDrawer`. Scope and period SHOULD be in the page header.
- Active filters MUST be visible outside the drawer, because they change the population. They SHOULD be removable one by one.
- Autofocus SHOULD only be used on pages with a single task, such as login. A list MUST NOT take the focus on load, because screen readers then skip the title. A page whose main task is the search MAY set it.

### Prevent errors and recover

- Limits and formats SHOULD be shown before the input, not only in the error.
- An action with loss of data or access MUST ask for a confirmation that names the object and the effect.
- A form that starts something SHOULD NOT start it twice on a double click. Where a second start does harm, the server MUST prevent it.
- A failed process MUST say that it failed. It SHOULD say why, if this is known, and what the user can do next. "The import failed." alone is not enough.

## Tables and lists

- Tables, charts and select lists MUST order the values of a property by their meaning, not by the alphabet: size from small to large, location from rural to urban, care level from basic to full. Descending is the reverse. The order of the enum cases (`HospitalSize`, `HospitalLocation`, `HospitalTier`) is the source.
- Lists with sorting, paging or row actions SHOULD use `DataTable`. A small fixed set of figures MAY use a plain Tabler table.
- Text SHOULD be left-aligned, numbers right-aligned (`text-end`). The unit MUST be in the header or next to each value.
- A plain table MUST have `th scope="col"` or `scope="row"` and a name: a caption (may be visually hidden) or `aria-labelledby` with the card title.
- The title of a row MUST be the link that opens the record. The title is the value by which people name the record: the name of a hospital, the indication of an allocation. A table MUST NOT add a second link or icon that only opens the record. Its title column MUST NOT be hidden by the column picker (#3034). A list whose title is not clearly a link to the record, such as the indication of an allocation, MAY make the whole row clickable with `rowLink`. Other links in the row keep their target.
- Actions of a row MUST use `rowActions` of `DataTable` (#3034). They stand in the last column, and on the right of the title in a card. A table MAY have one primary action, whose label names a task, such as "Review"; it MAY lead to the same page as the title. All other actions stand in the "more" menu. A narrow table shows only the icon of the primary action. A row MUST NOT offer an action the user may not run.

```twig
{# Do: the title opens the record, the action names a task #}
<twig:DataTable rowNameProperty="name" :rowActions="[
    { key: 'review', label: 'btn.indication.review', labelDomain: 'allocation', icon: 'tabler:clipboard-check', primary: true, route: '…', routeParams: { publicId: 'publicId' } },
]" … />

{# Don't: an own column with a button that only repeats the title link #}
{ key: 'open', type: 'custom', label: '', cellTemplate: '@Context/_open_button.html.twig' }
```

- Properties of a record SHOULD be shown as a Tabler `datagrid`, without "Label: **value**" lines on the same page.

## Navigation, overlays and motion

- Tabs SHOULD change the view of the same content, and `SectionNav` SHOULD lead to sibling pages. A `btn-group` that toggles a display option MUST set `aria-pressed`.
- A switch with three or more choices MUST use `ChoiceSwitch`. Below 768 px (`md`) it is a dropdown whose button names the current choice, from `md` upward a button group. A toolbar that needs more room MAY use `lg`. A switch with two choices SHOULD stay a button group on every screen.
- Links with the same target SHOULD have the same text.
- Drawer, modal or page is a decision by context. Usual choice: a drawer for filters and additional information, a modal for a short decision or a small form, a page for a longer form or content with its own address. Comparable functions SHOULD make the same choice.
- A modal or drawer MUST return the focus to its trigger and close with Escape. The shared components do this.
- Fixed elements, such as the feedback button, MUST NOT cover content or controls at the end of the page. The page MUST keep free space below its content, so that everything can be scrolled into view.
- Motion SHOULD only show a change of state. Ordinary transitions SHOULD NOT take longer than about 300 ms. Endless motion SHOULD only show a running process. All own animations MUST stop with `prefers-reduced-motion: reduce`.

## System states

| State | Pattern | Rule |
|---|---|---|
| Loading | `Placeholder` in the shape of the content | reserve the place, no spinner for page parts |
| Empty, no data yet | `EmptyState` | say why, offer the next step |
| Empty, filtered | `EmptyState` with "reset filters" | say what to change |
| Empty, no access | `EmptyState` | offer to request the access, if the user may do that |
| Data states of a figure | see [Data states](#data-states) | |
| Error in a part | `Alert` danger with retry | the rest of the page stays usable |
| Not permitted | error page 403 | do not mention what exists behind it |
| Success | toast after a redirect, `Alert` if the user must act | |
| Disabled | `disabled` and a visible reason | prefer to hide an action the user can never use |

- An `EmptyState` MUST NOT be a dead end. It MUST offer at least one link or button that leads on: reset the filters, change the period or scope, start the first entry, or request access. If nothing specific fits, link to the overview of the area.
- The action MUST be one that this user may use.

### Waiting

- An action SHOULD show a reaction at once: a disabled button with a running sign, a placeholder, or the new state.
- A process without a known length SHOULD say "running". A bar with a percentage MUST show a measured progress.
- A long process SHOULD run in the background, so that the user can leave the page and find the result later.

### Privacy

The protection goal is the one of [ADR 058](../02-architecture/decisions/058-differencing-between-published-results.md#protection-goal):
prevent, or make harder, that figures of single foreign hospitals are determined, as far as this is proportionate. These
guidelines add no further guarantee. In particular, they do not promise that no withheld value can ever be reconstructed.

- A view MUST NOT bypass or weaken an existing privacy or access rule ([rules](../04-features/statistics/statistics-filter-and-scope.md)).
- A view MUST NOT create a new avoidable leak. Tooltips, chart heights, sort orders, counts, notes and the page source are part of what is shown.
- A view that publishes a new figure or a new rating on foreign hospitals MUST be checked against ADR 058 before the implementation.

## Figures and charts

### Data states

A figure has one of these states. They MUST look different:

| State | Meaning | Shown as | Accessible text (DE / EN) |
|---|---|---|---|
| Zero | observed, the value is zero | `0` | |
| Missing | not recorded or not available | `–` | nicht verfügbar / not available |
| Not applicable | the figure is not defined here, for example a share of zero cases | `n. a.` (DE), `n/a` (EN) | nicht anwendbar / not applicable |
| Withheld | there is a result that may not be shown | the existing withheld state | text of the notice |

**Incomplete is an additional property, not a fifth state.** It says that the data behind the figure is incomplete. A shown
value can be incomplete, also an observed zero. Then the value stays visible. The hint on the data quality MUST stand at the
central figure of the page, and SHOULD NOT be repeated at the figures below it. It MUST be shown only to administrators and to
users whose scope contains only their own hospitals. Time series mark single points, see [Time series](#time-series).

- **Withheld** has three forms, and new code MUST use them: a placeholder with a notice for a whole result; the component `Statistics:HiddenValue` for a single value of a table or list; and the texts "verborgen", "< 10" or "< 3 Krankenhäuser" for a single value of a tile, a text, a chart tooltip, a CSV export or a printed page. `Statistics:HiddenValue` shows a symbol with the reason as tooltip and prints the text. The page MUST also explain the rule in a visible note, because a tooltip alone is not enough. A chart whose values are all withheld MUST show the placeholder, also when the other values are zero: it draws nothing either (`allHidden` of `ChartCard`). A chart in which some values are withheld MUST say so next to the chart. The placeholder SHOULD have the shape of the chart it replaces, and it SHOULD offer the reader a way to a selection with values (block `hiddenActions`). With several such charts on a page, only the first one shows the buttons.
- A share with the denominator zero MUST NOT be shown as 0 %. It is not applicable.
- A chart with observed zeros is a result and MUST be drawn. A selection without any case, or without data, SHOULD show an `EmptyState` instead of axes.
- The state MUST be chosen only from information that may be shown to this user. If the difference between two states would reveal something, use the withheld state for both. For example, "no data from this hospital" can itself be protected.
- "k. A." is a value from the source data ("keine Angabe"). It MUST NOT be used as a sign for one of these states.

### Data coverage of a period

"For which part of the period do we have data?" has one display on all pages (#3247). The same state MUST have the same
name and the same look:

| State (`CoverageState`) | Meaning | Look | Name (DE / EN) |
|---|---|---|---|
| `Covered` | data for the whole month or the day | blue, with counts in four shades | Abgedeckt / Covered |
| `Partial` | data only for some days of the month | blue, hatched | Teilweise abgedeckt / Partly covered |
| `NoRecords` | data was delivered, without records | white with a dot | "Ohne" and the noun of the page, for example Ohne Zuweisungen / No allocations |
| `Gap` | no data between periods with data | yellow with a dash | Mögliche Lücke / Possible gap |
| `NotDelivered` | no data after the last delivery | empty cell | Noch keine Daten / No data yet |
| `InProgress` | the current month | dashed frame | Laufender Monat / Current month |

| Purpose | Form |
|---|---|
| All data of a hospital | one cell per month, one row per year (`CoverageMonthGrid`) |
| One import | one cell per day, the calendar of the import page |
| Which gaps exactly | a table with from, to and duration (`CoverageGaps`), next to a graphic or alone |

- A gap MUST be called "possible". The data does not prove that something is missing.
- A graphic MUST have a legend (`CoverageLegend`) with the states it can show, and a text for screen readers.
- Pages MAY decide by different rules when a month is covered, because they rest on different data. The documentation of the page MUST name its rule.
- A display of volumes, for example cases per year, answers another question. It MUST NOT be called data coverage. In the data catalog it is "Datenbestand" / "Available data".
- Who may see the gaps of a hospital follows the page. The component does not check it.

### Population and denominator

A reader needs to know what a share refers to. There are four cases:

| Case | Rule |
|---|---|
| Several figures with the same population | One central figure is enough and preferred, for example the card with all allocations in the scope and period. Do not repeat it |
| An analysis with a different population | Name the population at the analysis: "of 702 admitted patients" |
| Population reduced by missing values or an additional filter | Show `n` at the figure: "from 2,091 values" |
| The denominator may not be published | It MUST NOT be shown or hinted at. Privacy comes first |

- Figures below a central figure MUST have the same population. A figure with a different one MUST say so, as far as this may be shown.
- `n` SHOULD be shown where it helps to judge a figure, above all for medians, small groups and comparisons. KPI cards for an
  average duration are an exception, see the next rule.
- A KPI card for an average duration, for example the transport time, MUST show the mean, name it in the label, and show
  neither IQR nor `n`. The cards then look the same on every page and stay easy to read. Median, IQR and `n` belong in a
  table or a chart of the analysis. A total, for example the closed time, is not affected.
- Denominators, totals, `n`, tooltips and notes MUST follow the [privacy rules](#privacy). A note MUST NOT show a figure that the page withholds elsewhere, or that gives it directly, for example the total and all other parts.
- For a denominator below 20, the count SHOULD come first and the share SHOULD NOT stand alone. This is a convention of this project for readability. It is not a statistical standard and not a privacy threshold.

### Numbers

| Case | Rule | DE | EN |
|---|---|---|---|
| Count | no decimals, thousands separator | 1.240 | 1,240 |
| Share | one decimal, non-breaking space before % in German | 55,6 % | 55.6% |
| Count and share | count first, share in parentheses | 75 (55,6 %) | 75 (55.6%) |
| Change of a share | percentage points | +1,7 %-Punkte | +1.7 pp |
| Duration | `min`, no point | 40 min | 40 min |
| Long duration (closures) | largest units first, filter `closure_duration` (#3300) | 1 Wo. 5 Tg. 14 Std. | 1 w 5 d 14 h |
| Median (tables, charts) | with IQR and `n` where space allows | 40 min (IQR 24 – 61, n = 304) | same |
| Date | `format_date('medium')` | 21.12.2026 | Dec 21, 2026 |

Numbers and dates MUST be formatted for the language of the application, in Twig, PHP and JavaScript. Visible text SHOULD
NOT use `sprintf` or a fixed `|date('d.m.Y')`. Machine formats (exports, `datetime` attributes) MUST NOT change with the display.

### Rounding limits

Rounding MUST NOT turn a positive share into zero, or an incomplete share into all:

| Exact share | DE | EN |
|---|---|---|
| 0 | 0,0 % | 0.0% |
| above 0, would round to 0.0 | unter 0,1 % | less than 0.1% |
| below 100, would round to 100.0 | über 99,9 % | more than 99.9% |
| 100 | 100,0 % | 100.0% |

- Narrow tables MAY use "< 0,1 %" and "> 99,9 %".
- The rule changes the visible text only. Calculations, sorting, chart values and exports MUST keep the exact value.
- It applies to values that may be shown. A withheld value MUST stay withheld.
- Rounded shares can add up to 99.9 or 100.1 %. They MUST NOT be corrected.
- More decimals MAY be used where the domain needs them. One table column SHOULD have the same number of decimals.

How to apply these rules (#2998, #3173):

| Where | Share | Count | Factor |
|---|---|---|---|
| Twig | `value\|format_share`, short form `value\|format_share(short: true)` | `value\|format_count` | `value\|format_factor` |
| `KpiCard` | `format="share"` | the default | – |
| PHP | `ShareFormatter::format()` | `LocaleNumberFormat::count()` | `LocaleNumberFormat::factor()` |
| JavaScript (charts) | `formatShare()` in `assets/lib/format-number.js` | `formatCount()` | `formatFactor()` |

- A translated sentence MUST get a share as formatted text, for example `{percent}`, not `{percent, number}%`. Only the
  formatter knows the rounding limits.
- The short form is for table cells, chart axes and tooltips; text and tiles use the long form.
- KPI cards and sentences drop a zero decimal (`25 %`, `100 %`, but `12,3 %`), with `format_share(dropZeroFraction: true)`.
  Tables keep it, so a column lines up.
- A message that shows a share and, in other variants, a plain number (years, minutes) gets two parameters: the
  formatted share (`percentA`) and the number (`valueA`).
- Chart axis ticks drop a zero decimal too (`formatShare(value, undefined, { dropZeroFraction: true })`); tooltips keep
  it, like tables.
- A template or a translated text MUST NOT add the percent sign to a number by hand. A relative change uses
  `format_percent_number` in Twig and `LocaleNumberFormat::percent()` in PHP.
- A difference of two shares in percentage points uses `formatShareChange()` (`+1,2 %`); the rounding limits do not
  apply to it.
- The tooltip of a box plot shows its values with at most one decimal, with `formatDecimal()` in the same file. The unit is on
  the axis.
- PHP and JavaScript pass the same cases in `tests/Fixtures/NumberFormat/cases.json`.

### Charts

- Every chart MUST have a title that names the measure. The population MUST be clear. Axis titles MUST name the unit, if there is one.
- Bars MUST start at zero. A line chart with a cut axis MUST say so in the axis title or a note.
- A value axis MUST have round steps (1, 2, 5, 10, 20, 25, 50, 100 and so on), and its numbers MUST have the format of the page language (`2.500` in German, `2,500` in English). Counts MUST have whole-number ticks. Use `forceNiceScale: true` without a calculated `max`; if the end of the axis must be calculated, use `roundAxis()` in [`axis-steps.js`](../../assets/lib/axis-steps.js).
- Series SHOULD use the chart palette of the project, not the default of ApexCharts.
- A chart with more than one series MUST have a legend or direct labels, and a second feature besides colour (order, marker, dash, label).
- A line SHOULD connect measured values straight. A smoothed curve shows values that nobody measured and MUST NOT be used for counts.

### Time series

A point of a time series has one of three levels of data:

| Data in the period of the point | Shown as |
|---|---|
| Complete | the value, also if it is zero |
| Partly available | the value, marked as incomplete for users who may see this (see below) |
| Not available | no value. The line has a gap |

- A zero is observed if data exists for the period and no case matches the selection. A period without data MUST NOT be drawn as zero.
- Missing values MUST NOT be replaced by zero or by interpolation. A method that estimates values needs a reason, a name in the chart and the approval of the maintainer.
- A moving average MUST use a fixed calendar window, for example three months, and the label MUST name it. The window MUST NOT stretch over a gap to collect enough values. If a month of the window has no value, the average has no value there. If a month is only partly available, the average is incomplete too.
- If the reason for a gap may not be shown, the point still has no value, with a neutral text: "keine Fälle oder keine Daten". If even that would disclose protected information, the chart MUST be withheld. It MUST NOT show a zero, or a value that looks complete.
- A result of several hospitals changes when hospitals join or miss a month. If this may not be shown per month, the chart SHOULD NOT carry a general note about it, because the note distracts on every chart. If a hint is needed, it belongs in the data quality drawer. It MUST NOT show which month or which hospital is affected. The level of the temporal data coverage in the drawer is an exception: it follows the chosen period, also for a single month ([ADR 058](../02-architecture/decisions/058-differencing-between-published-results.md#temporal-data-coverage-in-the-data-quality-rating-3004)).
- The mark for a partly available point MUST be shown only to users who may see the data of every hospital of the scope: administrators, and users whose scope contains only their own hospitals. For all others the point keeps its value and has no mark.
- A running period, for example the current month, MUST be left out or marked as incomplete.

**Chronological or seasonal:** these are two different questions, and the choice and the title MUST name which one is shown.

| View | Question | Axis |
|---|---|---|
| Chronological | How did it develop? | each month, quarter or week with its year |
| Seasonal | Is there a pattern within the year? | January to December, quarter 1 to 4, or week 1 to 53, over all years |

- A chronological axis over more than one year MUST show the year. Calendar weeks MUST use the ISO week year, because the days around New Year can belong to a week of the other year.
- A seasonal view MUST name the years it contains. A sum over an uneven number of years is misleading. It SHOULD show a mean per year, based on the years in which the period is completely available.
- A week, month or quarter that the chosen period cuts off MUST be marked as incomplete or left out.
- A saved analysis MUST NOT change its statistical meaning without notice.

### Comparing data

- Compared charts SHOULD have the same scale, categories, order and unit. If a scale or a population differs and this matters for the reading, the page MUST say so.
- Groups of different size SHOULD be compared by shares, with the case numbers next to them, if they may be shown.
- Both sides MUST be named with their real name and period.
- The comparison rule MUST be applied to each side ([rules](../04-features/statistics/statistics-filter-and-scope.md)).

### Alternatives to charts

- A chart SHOULD have an alternative that needs no sight and no mouse: a table, an export, or a sentence with the main result. If the page shows the same values as a table, this is enough.
- The accessible name of a chart MUST be translated and name the measure.
- The alternative MUST follow the same privacy and access rules as the chart, and MUST NOT contain more than the chart may show.

## Wording

- The [i18n glossary](../06-reference/glossary-i18n-de.md) MUST be used: "Zuweisungen" for allocations, "Fälle" for counters. "Einsätze" MUST NOT be used for allocations.
- One thing SHOULD have one name: menu entry, page title, breadcrumb and card title use the same words.
- German texts MUST use the formal address and the gender colon.

## Accessibility

The goal is [WCAG 2.2](https://www.w3.org/TR/WCAG22/) level AA. Beyond the rules above:

- All functions MUST work with the keyboard. The focus MUST be visible (2.1.1, 2.4.7) and not covered by fixed elements (2.4.11).
- Targets MUST be at least 24 by 24 CSS pixels or have enough distance (2.5.8). Prefer 40 pixels on phones.
- Pages MUST work at 320 CSS pixels without scrolling in two directions, except data tables, charts and maps (1.4.10).
- An `id` MUST be unique on the page. A partial that writes an `id` SHOULD take it from a parameter with a specific name, because Twig includes also see the variables of their caller.
- Updates without a page load MUST be announced (`role="status"`) when the user would otherwise miss them (4.1.3).

## Plugins

Plugins MUST follow the same rules and use the shared components and Tabler classes. Domain colours of plugins:
[domain-colours.md](domain-colours.md#plugins). Shared Twig components are part of the
[plugin API](../02-architecture/plugin-api.md). A new, changed or removed property follows its
[rules for changes](../02-architecture/plugin-api.md#change-the-api). Own CSS in a plugin MUST use a prefix with the plugin name and SHOULD use Tabler variables.

## Using the review areas as references

The identifiers UI-01 to UI-30 of the [checklist](ui-review-checklist.md) are permanent and MUST NOT change. They are used in
issues, pull requests, findings and component documentation. Rules and questions can become more precise. The number of a
retired area MUST NOT be used again.

## Changing this document

A new or changed rule MUST have a reason and the approval of the maintainer, and goes through a normal pull request. If a
rule changes a component, update [twig-components.md](twig-components.md) in the same pull request.

## References

The rules are one project standard. These sources gave reasons and criteria, no foreign design system is adopted as a whole:
[NN/g usability heuristics](https://www.nngroup.com/articles/ten-usability-heuristics/),
[NN/g visual design principles](https://www.nngroup.com/articles/principles-visual-design/),
[Laws of UX](https://lawsofux.com/) (including the Gestalt laws of proximity, similarity and common region),
[Refactoring UI](https://www.refactoringui.com/),
[Carbon](https://carbondesignsystem.com/),
[Atlassian Design System](https://atlassian.design/),
[Apple Human Interface Guidelines](https://developer.apple.com/design/human-interface-guidelines) (concepts only),
[WCAG 2.2](https://www.w3.org/TR/WCAG22/).
