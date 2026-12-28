# Frontend architecture

The frontend uses Symfony Asset Mapper, Stimulus, Turbo, and Live Components. There is no Webpack or Vite build step.

## Asset Mapper

- Entry: `assets/app.js` (imports `bootstrap.js`, CSS, Tabler)
- Config: `config/packages/asset_mapper.yaml` — path `assets/`, `missing_import_mode: strict` (prod: `warn`)
- Import map: `importmap.php` — registers Stimulus, Turbo, Live Component, ApexCharts, Leaflet, Turf, `es-module-shims` (self-hosted import-map polyfill), and other dependencies

Additional entrypoints: `admin-kpi`, `admin-page-form`, `error-page`.

`assets/admin-trix-blocks.js` is not an entrypoint but a classic script that the page and blog post CRUD controllers add
with `addJsFile()` (#1665). It makes the Trix editor store plain blocks as `<p>` and keep `<h2>`, `<h3>` and `<h4>`
from pasted or existing HTML. Enter in a plain paragraph starts a new `<p>` (Trix would add a `<br>` inside the same
paragraph); Shift+Enter keeps inserting a line break. The editor offers no heading button: headlines that structure a
page belong in headline blocks, and `<h1>` stays out because the page title is the page's `<h1>`.
`assets/styles/admin/trix-content.css`, added with `addCssFile()`, styles headings and paragraph spacing inside the
editor, so a new paragraph and a line break look different.

Image snippets of the media library (`MediaImageFigureHtmlBuilder`, `figure.page-content-image`) would lose their
figure, link, lightbox, alt text and size, because Trix rebuilds an `<img>` as its own attachment. The script turns
them into Trix content attachments that carry the original snippet (content type `application/vnd.cois.media-figure`):
stored snippets before the editor loads them, and pasted ones in a capture-phase `paste` listener, since the media
library copies the snippet as plain text (#2078). Trix shows such an attachment as a block it does not edit. On save,
`MediaFigureAttachmentUnwrapper` (Content) puts the snippet back before `PageContentSanitizer` and
`PostContentSanitizer` sanitize, as a top-level `<figure>` without the empty paragraphs the HTML parser leaves.
A caption is a plain `<figcaption>` inside the figure, so it travels with the snippet (#2551). The sanitizer allows no
classes on it; `.page-content-image figcaption` styles it, also in the page image block.

Trix configuration has to run from a classic script in `<head>`: the editors start while the page is parsed, before
entrypoint modules run, so a `trix-before-initialize` listener in a module comes too late. The Enter handling wraps
`editor.composition.insertLineBreak`, an internal of the Trix version EasyAdmin bundles (2.1); check it after
EasyAdmin updates.

### ApexCharts

Charts use **ApexCharts 8.10.1**. The import map entry `apexcharts` pulls in `apexcharts/core`; [`assets/lib/load-apexcharts.js`](../../assets/lib/load-apexcharts.js) imports the main module and uses its default export. That module registers chart types and the exports feature (`dataURI`) on load. Do not import `apexcharts/core` on its own — PNG export then throws because the exports feature is not registered.

These version-specific details stay in place because 8.10.1 still depends on them:

- `plotOptions.bar.borderRadiusWhenStacked: 'last'` in [`build-analysis-chart-options.js`](../../assets/lib/build-analysis-chart-options.js). The library default is `'all'`, which rounds both ends of a stacked bar. The v7.0 note that this option was removed does not match the library: 8.10.1 still has it.
- Axis title config always includes a `text` key. ApexCharts reads `axis.title.text` without checking that `title` exists.
- PNG export sets an explicit font stack. Off-screen export cannot resolve `fontFamily: 'inherit'`.
- Since 8.6 ApexCharts reserves the chart height with `min-height` on `.apexcharts-canvas` instead of on the element
  the chart is drawn into. Chart hosts with Tabler's `.chart-sm` or `.chart-lg` (fixed heights of 2.5rem and 15rem)
  would keep that height and the chart would overflow the card, so `charts.css` sets them to `height: auto` once a
  chart is inside.

ApexCharts is not covered by the project's MIT licence. It is used under the free terms of its
[licence](https://apexcharts.com/license) for open-source projects, which ask to point to that licence and not to
present ApexCharts as part of the project's licence. The README and the public page `/data-sources` (section
"Software", `DataSourceCatalog::software()`) do that (#2466). Premium features (for example trellis, waffle,
raincloud) need a paid key and show a watermark without one; do not use them.

#### Light and dark mode

Chart colours for the two colour schemes are set globally, not per chart (#1278):

- [`assets/styles/charts.css`](../../assets/styles/charts.css), loaded by the `app` and `admin-kpi` entrypoints, styles axis and legend text, grid lines, axis lines and ticks, heatmap cell gaps, marker rings, box plot lines (box border, median, whiskers) and tooltips for every ApexCharts chart. It uses Tabler variables, with Bootstrap fallbacks for EasyAdmin pages. Tabler's colours are `light-dark()` values, so charts follow the colour scheme and a theme change without re-rendering.
- Controllers and option builders do not set `chart.foreColor`, `grid.borderColor`, `theme.mode`, `tooltip.theme` or colours for axis titles. An explicit value would override the global rules in one chart.
- Data colours that must be plain colour values in the options (empty heatmap cells, neutral series, bar separators) come from [`assets/lib/chart-colors.js`](../../assets/lib/chart-colors.js): `chartColors(element)` returns the light or dark set, based on `isDarkTheme()` in [`chart-theme.js`](../../assets/lib/chart-theme.js). These values are read when the chart renders; after a theme change they apply on the next render.
- The PNG export of analysis charts always uses the light colours.
- ApexCharts' own `--apx-fore` and `--apx-grid` tokens are not used: ApexCharts copies them into SVG attributes, where `light-dark()` does not work.

#### Labels in tooltips and legends

ApexCharts writes the tooltip title, series names in the tooltip and legend texts as markup; axis labels are plain SVG text. Leaflet does the same with tooltip strings. Labels can be free text, such as hospital names, so escape them where they become markup (#2514):

- Leaflet tooltips pass names through `escapeHtml()` from [`assets/js/geo-map/escapeHtml.js`](../../assets/js/geo-map/escapeHtml.js).
- Analysis charts set `tooltip.x.formatter`, `tooltip.y.title.formatter` and `legend.formatter` from [`assets/lib/escaped-chart-labels.js`](../../assets/lib/escaped-chart-labels.js). Categories and series names in the options stay unescaped, so axis labels do not show `&amp;`.

#### Single points in line charts

Line and area charts draw no markers, only the line. With a single point (for example one month in the selected period) there is no line, so every line and area chart takes `markers` from [`assets/lib/chart-markers.js`](../../assets/lib/chart-markers.js): `lineMarkers(pointCount, markers)` returns a visible marker for exactly one point and the chart's own options otherwise (#1284). `seriesPointCount(series)` counts the points of charts without a shared category list.

Not part of this upgrade. Add them only when a chart needs them:

- Box plot jitter via `plotOptions.boxPlot.points`, once hospital or explorer distributions supply the raw observations.
- Violin, sunburst, icicle, trellis, the canvas renderer, storyboard, and ink. They need extra entry points and are unused by the current line, area, bar, heatmap, and box plot charts.

## Stimulus

`assets/bootstrap.js` starts `@symfony/stimulus-bundle`.

Custom controllers live in `assets/controllers/*_controller.js`. Examples:

| Controller | Area |
|------------|------|
| `dashboard-charts` | Statistics dashboards |
| `geo-map`, `case-flow-charts` | Geographic / case flow (shared Leaflet kernel in `assets/js/geo-map/`; tiles come from `<meta name="map-tiles">` in the base layout, see `MAP_TILE_URL`) |
| `hospital-population-charts`, `hospital-population-map` | Hospital population |
| `benchmarking-charts` | Benchmarking |
| `analysis-chart`, `generic-analysis-chart` | Analysis views |
| `encounter-overview-chart` | Bar and box plot charts of the encounter overview; suppressed counts arrive as `null` and are not drawn |
| `catalog-orientation-map` | Explore allocation/hospital orientation map (Leaflet, Turf) |
| `result-count-mirror` | Copies DataTable `#result-count` into the page header after Turbo frame loads |
| `data-table-search` | Keeps a DataTable search field inside a reloading Turbo frame in step with the list (#954) |
| `bulk-selection` | Row selection, count and toolbar for DataTable bulk actions and the notification inbox |
| `geo-map`, `isochrone-origin-map` | Statistics hospital-scope travel-time isochrone heatmap (Leaflet, Turf); widgets use `geo-map` |

`assets/controllers.json` enables `@symfony/ux-live-component` and `@symfony/ux-turbo`.
The `turbo-core` entry keeps the autoimport of `mercure_stream_source_element.js` that Symfony Flex adds from the
`@symfony/ux-turbo` package config (#1305). It only registers the `<turbo-mercure-stream-source>` custom element and
opens no connection while no page uses that element; `mercure-turbo-stream` stays disabled. Keeping it stops
`composer update` from re-adding it as an unrelated diff.

## Live Components

Four Live Components in `src/`:

| Component | Template | Purpose |
|-----------|----------|---------|
| [`AnalysisExplorerShell`](../../src/Statistics/AnalysisExplorer/UI/LiveComponent/AnalysisExplorerShell.php) | `@Statistics/analysis_explorer/AnalysisExplorerShell.html.twig` | Interactive Explorer configuration and execution |
| [`BenchmarkSelectionForm`](../../src/Statistics/Benchmarking/UI/LiveComponent/BenchmarkSelectionForm.php) | `@Statistics/live/BenchmarkSelectionForm.html.twig` | Live benchmark selection form |
| [`TopListComparisonSelectionForm`](../../src/Statistics/UI/LiveComponent/TopListComparisonSelectionForm.php) | `@Statistics/live/TopListComparisonSelectionForm.html.twig` | Scope and period selection for one Top List comparison side |
| [`InsightCompareSelectionForm`](../../src/Statistics/UI/LiveComponent/InsightCompareSelectionForm.php) | `@Statistics/live/InsightCompareSelectionForm.html.twig` | Comparison subject selection on an Insight |

Routes: `config/routes/ux_live_component.yaml`

## Debugging with UX Inspector

[Symfony UX Inspector](https://symfony.com/bundles/ux-inspector/current/index.html) shows the Stimulus controllers, Live Components and Turbo frames on the current page. It is a development tool only:

- `symfony/ux-inspector` is a `require-dev` package, and the bundle is registered for `dev` only (`config/bundles.php`).
- Routes and config are wrapped in `when@dev` (`config/routes/ux_inspector.yaml`, `config/packages/ux_inspector.yaml`). The bundle also stays off when `kernel.debug` is false.
- The dev firewall covers `/_ux/inspector.js`, so loading the script never starts a session.
- [`UxInspectorNotExposedTest`](../../tests/Shared/Functional/Security/UxInspectorNotExposedTest.php) fails if the bundle is registered outside `dev`.

**Opening it:** click the small pull tab on the right edge of the page, or type `u` then `x` outside a form field. It works on every HTML page, including EasyAdmin, and next to the Web Debug Toolbar (the toolbar itself is ignored). The profiler, `/_wdt`, `/_error` and `/_fragment` are excluded.

**What it shows:**

- Stimulus: values (with defaults), CSS classes, targets (also missing ones), actions (also missing methods), outlets and parent/child controllers.
- Live Components: LiveProps, models, actions, listeners, loading and polling settings, child components.
- Activity log ("Show activity"): Live Component requests, model changes and re-renders, Turbo frame loads and streams, controller events dispatched via `data-action`.

**Stimulus connection:** `assets/bootstrap.js` sets `window.Stimulus = app` when `app.debug` is true (it follows `kernel.debug`). This lets the Inspector read controller details beyond the HTML attributes. It reuses the existing Stimulus application; no application code reads `window.Stimulus`. EasyAdmin pages start their own small Stimulus application in `assets/admin-kpi.js`; it is connected the same way, but only when the `<ux-inspector>` element is on the page (dev with debug on).

**Limits:** the Inspector is experimental and its API may change, so nothing in the application may depend on it. It only reads the page. Stimulus `connect()` and `disconnect()` are not shown in the activity log. It needs a modern browser (Baseline 2024).

## Colocated templates

Twig templates are colocated with controllers under `src/*/UI/Twig/templates/`. See [../02-architecture/decisions/004-colocated-templates.md](../02-architecture/decisions/004-colocated-templates.md).

## Icons

Icons render with `ux_icon()` / `<twig:ux:icon>` (Symfony UX Icons). Every used icon is committed as SVG in
`assets/icons/<prefix>/<name>.svg`; the app does not rely on fetching icons from `api.iconify.design`.

When you use a new icon:

```bash
bin/console ux:icons:import tabler:user-plus
```

`bin/console ux:icons:lock` finds names written in templates, but not names that come from PHP (presenters, enums,
view models) and reach the template as a variable. Import those by name. `IconFilesTest`
(`tests/Shared/Unit/UI/`) scans `src/`, `templates/`, `config/` and `assets/` for icon names and fails if an SVG is
missing. On-demand Iconify is off in every environment (`config/packages/ux_icons.yaml`): the app renders committed
SVGs only, so import a new icon before you use it. A missing icon fails rendering in dev and test (and the tests)
instead of calling the network; in prod it renders nothing, so the page still loads (`ignore_not_found`, #2578), and `asset-map:compile`, which warms the icon cache, works without access to `api.iconify.design`
(#2353).

Content icons, the icons editors choose for pages, help articles, highlight blocks, cards and features, come from
`ContentIconCatalog` (`src/Content/Application/Icon/`, #2569). To offer another one, import it, add it to a category
there and add its label as `content_icon.icon.<name>` in the `content` domain (EN and DE).

## Explanatory texts on admin pages

Admin pages show data and actions, not explanations (#1494). Add a visible explanatory text (intro, definition,
hint under a heading, footnote, CRUD page help) only when an admin would otherwise misread a number and decide
wrongly, trigger an action with consequences they cannot see, or miss a legal or privacy obligation the page has to
state. Warnings, empty states, confirmation dialogs and form field help are not affected.

Put a short explanation that is still useful into a tooltip on an info icon next to the label:
`{{ include('@Admin/_info_tooltip.html.twig', {text: 'key'|trans({}, 'domain')}) }}`. For an EasyAdmin action use
`setHtmlAttributes(['title' => new TranslatableMessage(...)])`. Definitions and background belong in `docs/`.

## Small screens

Rules from the mobile review (#954) that apply to every page, in addition to the `PageHeader`, `SectionNav` and
`Breadcrumbs` rules in [twig-components.md](twig-components.md):

- `min-w-0` is a project utility in `assets/styles/app.css` (`min-width: 0`); Bootstrap and Tabler do not ship it. Put it
  on a flex or grid child that holds `text-truncate` or long text, otherwise the child keeps its content width and the
  row overflows.
- Below 992 px rows with `g-4`/`gx-4` (and `g-5`/`gx-5`) get a 1rem horizontal gutter, so they fit the container's
  side padding.
- The pagination theme (`@Shared/pagination/theme.html.twig`) shows only the arrows for previous and next below 576 px;
  the links keep their accessible names.
- Card headers and button rows that can hold a title and actions use `flex-wrap` with a `gap`, so the actions move
  below the title instead of past the screen edge.

## Print layout

`assets/styles/print.css` is the shared print stylesheet of the application (not the admin area). It
applies automatically when the browser prints and does not change the screen layout.

- Mark page-specific controls with `d-print-none`. This includes a card or a card footer that holds only buttons,
  because the buttons themselves are hidden (#3220). Page titles stay visible, even inside a
  `.page-header.d-print-none`.
- Printed output is always light and A4. DataTables stay tables on paper instead of switching to
  their mobile cards.
- A results table of the Analysis Explorer with more than 8 columns is printed on sheets of its own in landscape
  format, with short forms of the texts for hidden values. It is made for 26 columns (weekday by hour); above that,
  the printout says that columns can be missing (`ExplorerResultsTableViewModel`, #3148).
- `@media (max-width: 767.98px)` also applies to A4, because the paper is narrower. Use `@media screen and (…)` for
  rules that are meant for phones only (#3181).
- Table cards of equal height (`.card.h-100` in a `.row`) are printed as high as their content and stay on one page where
  they fit (#3150). Table cards in columns of a third are printed below each other in full width (#3190).
- A paginated DataTable prints the current page only and says so in its footer.
- Browsers leave out background colours. An element whose colour carries a meaning needs `print-color-adjust: exact`,
  for example the cells of the data coverage (#3168). `print.css` sets it for share bars (`.progress`), legend dots
  (`.legend`, `.status-dot`) and the legends of heatmaps and maps (#3299).
- The total of a table (`tfoot`) is printed once, at the end of the table, not on every sheet (#3299).
- Charts are scaled to the paper by `assets/lib/print-preparation.js`; controllers need no print code.
- Lazy Turbo Frames that have not loaded yet are left out of a printout from the browser menu. The
  print icon in the statistics header (`_includes/print_button.html.twig`) loads them first and is
  shown only on pages that have such frames.
- Every printout starts with the name of the application (`app.title`) on the first sheet (`print-header` in
  `base.html.twig`, #3161).
- Every sheet has a footer (#1403): page title, scope and period, then application, version and the date the page was
  loaded, and the page number. It uses the margin boxes of `@page`, which only take CSS strings.
  `setPageFooter()` in `print-preparation.js` copies the texts from the page before printing. A browser without margin
  boxes prints no footer. Chrome leaves out its own footer then.
- `@Statistics/_print_context.html.twig` prints scope and period below the page title, because the buttons that show
  them are hidden on paper. `_header_scope_actions.html.twig` includes it, also for plugin pages. "Last 12 months"
  gets its dates (`stats_print_period_dates()`), the end is the day the page was loaded. A page that compares two sides
  sets `statsHidePrintContext` and names both sides in its cards (`_compare_selection_card.html.twig`).
- Another page adds its own text to the footer with the attribute `data-print-context`.

## Development workflow

After changing JS or CSS:

```bash
make lint    # includes asset-related checks where applicable
```

No separate `npm run build` — Asset Mapper serves files directly.

## Related

- [translations.md](translations.md) — UI string domains
- [twig-components.md](twig-components.md) — shared Card, Alert, ActiveFilters, and FilterDrawer
- [../04-features/statistics/analysis-explorer.md](../04-features/statistics/analysis-explorer.md)
