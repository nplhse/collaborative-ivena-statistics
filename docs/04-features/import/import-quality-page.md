# Import quality page

**Audience:** administrators and developers working on import diagnostics.

The admin page *Data → Imports → Import quality* (`/admin/operations/import-quality`, route
`app_admin_dashboard_operations_import_quality_index`, #2113; in the Imports submenu since #2661) shows why rows of allocation imports were rejected, in
which imports, and whether a reason is new. The imports chart on the admin dashboard and its title link to it and pass
the dashboard period. Only administrators (`ROLE_ADMIN`) can open the page or use its actions; a view for hospital
users on their own hospitals is not part of v0.4.

Nothing on this page feeds the statistics, the data quality drawer or the score. For a full export of all rejects
use [reject-analysis.md](reject-analysis.md) (`app:import:analyze-rejects`).

## Scope

| Item | Rule |
|------|------|
| Imports | Allocation imports with status **Partial** or **Completed**. Failed, cancelled, pending and running imports and other import types are left out |
| Period | The last 30, 90 or 365 Berlin calendar days including today (switch, default 30) |
| Period assignment | An import counts when its export period (`exportStartsAt` – `exportEndsAt`) overlaps the period. Its rejected rows count with it; the rows' own dates are not used (they are often the rejected field). Imports without an export period are not counted |
| Hospital filter | Limits the period and the comparison window to one hospital |
| Comparison window | The 90 days before the period. An import counts there when its export period overlaps those days. An import that overlaps both the period and these days counts for both, so its reasons are known and not shown as new |

The numbers differ from the dashboard cards and chart on purpose: the dashboard counts imports on the day they were
created and includes failed imports ([kpi-aggregation.md](../kpi/kpi-aggregation.md)).

## Sections

- **Key figures:** imports, rows read, imported, rejected, rejection rate (rejected / rows read × 100) and the number
  of reasons with something new.
- **Most frequent rejection reasons:** one line per field + reason with rejected rows, imports and hospitals, and the
  values below it with their rows and imports, most rows first. A rejected row with several messages of the same
  reason counts once.
- **Drill-down:** per reason, the affected imports with their rejected rows of that reason; each links to the admin
  import detail and to the rejected rows of the import (*Import rejects*, filtered by import).

The page has no list of the latest imports (removed in #2661): the admin import list, one entry above in the menu,
shows the rejected rows and the rejection rate of every import.

## Reasons and values

`RejectReasonClassifier` turns each message of `import_reject.messages` into field + reason + value, using
`RejectMessageNormalizer` for the field and the value:

| Message shape | Field | Reason | Value |
|---------------|-------|--------|-------|
| `CODE \| Text \| field=x \| value="y"` (`ImportException::summarize()`: unknown references, invalid enums and dates) | `x` | `CODE \| Text` | `y` (everything between `value="` and the last quote) |
| `x: Text` (validation of the row DTO) | `x` | `Text` | the row's value of `x` (`RejectMessageNormalizer::DTO_FIELD_TO_ROW_KEY`) |
| anything else | `(unknown)` | the message | masked |

There is no stored reason code and no backfill; old and new rejects are read the same way.

**Values shown (privacy):** values are shown only for catalog and code fields (hospital, dispatch area, the dispatch area name of `state for dispatchArea`,
speciality, department, department closed, assignment, occasion, secondary transport, infection, PZC, indication and
secondary indication, gender, transport type and the yes/no fields). For every other field (free text `notes`, case
number `caseId`, dates and times, age, unknown fields) the page shows only *value present* or *(empty)*. Masking
happens before counting, so such values never reach the page or a URL. Raw rows are never shown; the import detail
page stays the place for single rows.

**New:** a field + reason is *new* when no import of the comparison window has it. A value of a known reason is *new
value* when no import of the comparison window has that value for the reason (for example a new unknown department).
Lines with something new are highlighted.

## Actions per reason and value

Each reason line and each value line offers:

- **Create** (value lines of catalog fields with a value only): opens the admin *New* form of the catalog
  (department, speciality, dispatch area, assignment, occasion, secondary transport, infection) with the value
  prefilled as name (`?prefillName=`, `CatalogNamePrefill`). The entry is only saved when the form is submitted.
  Creating an entry never starts a reprocess.
- **Add as alias** (value lines of department, speciality, assignment, occasion and infection with a value only): opens the admin *New* form
  of the alias with the value prefilled. Use it when the value is another spelling of an existing entry, for example a
  name used in another federal state. The import then resolves the value to that entry
  ([reference-catalog.md](reference-catalog.md)). Saving an alias never starts a reprocess.
- **Affected imports:** opens the import list (`/import`) with the filter *Rejection reason* (`rejectField`,
  `rejectReason`, optionally `rejectValue`), the type Allocation, the period as data period (`periodFrom`,
  `periodUntil`) and the hospital. The filter itself matches imports of any status and type with at least one rejected
  row of that reason (and value), within what the user may see; the list can therefore also show failed imports.
- **Reprocess all:** queues *all* imports of the scope with this reason (and value) as one batch run, not only the
  rows of one list page. The confirmation names the number of imports. `POST
  /admin/operations/import-quality/reprocess` (CSRF token `import_quality_reprocess`) recomputes the imports, then goes
  through `ImportBulkReprocessService` with `ImportVoter::DELETE` and `ImportVoter::REPROCESS` per import, like the
  [bulk action](bulk-actions.md) of the import list: same batch run, skip reasons and flash messages
  (`ImportBulkActionFlashes`), then the list opens filtered to the batch. There is no limit of 100 imports here.

## Code

| Part | Location |
|------|----------|
| Classification and masking | `src/Import/Application/Analysis/RejectReasonClassifier.php` |
| Scope, period, filter | `src/Import/Application/DTO/Quality/ImportQualityScope.php`, `src/Import/Application/Quality/` |
| Query (report, imports per reason, list filter) | `src/Import/Infrastructure/Query/ImportQualityQuery.php` |
| Page and reprocess action | `src/Admin/UI/Http/Controller/Import/ImportQualityController.php`, `src/Admin/UI/Twig/templates/operations/import_quality/` |
| Tests | `tests/Import/Integration/Query/ImportQualityQueryTest.php` (hand-checkable fixture), `tests/Admin/Functional/Controller/ImportQualityControllerTest.php` |

The query reads the rejected rows of the imports in chunks of 50 imports and keeps only the aggregated counts.
