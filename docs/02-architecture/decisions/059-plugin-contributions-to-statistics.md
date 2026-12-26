# ADR 059: Plugin contributions to statistics

**Status:** accepted (2026-12-20). Issues: #2843, #2844, #2845, #2862, #2868, #2869, #2876, #2877; later #2846, #2849.

## Context

ADR 057 made plugins separate Composer packages with their own plugin API version. Plugin API 1.0.0 is released with
application 0.5.0. Today a plugin can add its own statistics pages, but nothing to the statistics the core shows.

Facts that shape the decision:

- **Overview.** `app_stats_dashboard` has no extension point. Lazy blocks are Turbo frames with their own routes.
- **Explorer.** Dimension, data source and metric keys are enums of the Explorer layer; the layer below already uses
  strings, and saved views store strings. All result, cases-per-hospital and cell queries go through
  `GenericAllocationAnalysisSqlBuilder::compose()`; box plots use a second builder. Values that are NULL are never shown.
  Shares are computed before cell suppression, so hidden cells do not change the denominator. Results are not cached.
- **Privacy.** The rules are pure functions: `ComparisonPrivacyRule::isShown()` takes cases per hospital (the 85 % rule
  needs counts, not ids), `isShownWithRemainder()` takes cases per hospital in the scope and in all assignments (ADR 058,
  #2836 done), `CellSuppression` takes per cell the cases and the contributing hospital ids, plus partitions for
  secondary suppression.
- **Encounters and matching.** The core owns `encounter` with the effective assignment `encounter.allocation_id` (unique
  index `uniq_encounter_allocation`) and writes it through `EncounterAllocationAssignmentsInterface`. Plugins propose
  assignments; the ED visit plugin keeps its candidates and scores in its own table `encounter_match`. Clinical records
  use the encounter id as key (`ed_visit.encounter_id`).
- **Encounter grants** (`encounter_access_grant`) hold upload, review and view-cases flags per user and hospital, for all
  encounter data of the hospital, without a plugin dimension.

Forces: research needs encounter data across hospitals later under the same rules; during the pilot, encounter
statistics are restricted to hospitals for which the viewer holds all required permissions (`OwnHospitals`); plugins
should extend statistics without core changes and without breaking changes for small additions; the core enforces
privacy wherever it can; one maintainer.

## Decision

### 1. Principles

1. Reuse the core infrastructure for aggregation, filters, permissions, privacy, caching and display.
2. A new abstraction needs a concrete use case in the ED visit plugin or the test bundle.
3. No parallel structures and no speculative extensions.
4. Public contracts stay small, understandable and stable.
5. Future capabilities come as compatible minor versions; they are no precondition for 1.0.0.
6. Effort stays proportionate for a project with one maintainer.

The ED visit plugin is the productive reference, the `InpatientStay` test bundle the independent proof of the contracts.
Contracts use **string keys** (plugin keys with plugin prefix, core keys unchanged), **definition objects** (`final
readonly`, a new optional property with a default is compatible) and **small interfaces** (new capabilities as new
optional interfaces). **The host enforces, the plugin supplies:** the core renders, checks visibility and applies the
privacy rules; the plugin supplies metadata and data.

### 2. Fact sources and matching

- The core owns the link between allocation and encounter. Only the core decides which assignment is valid (today: an
  encounter with `allocation_id` set) and persists it. A plugin computes assignment proposals from its clinical facts
  and keeps its own candidate history (ED visit: `encounter_match`); its internal statuses mean nothing to statistics.
  Changes to the meaning of "assigned" happen in one place.
- An **encounter-based fact source** exposes `encounter_id` and reads only plugin tables. The core joins
  `allocation → encounter (allocation_id) → fact source (encounter_id)` in the statistics query. The hospital of a row is
  the hospital of the allocation; the core checks in the join that the encounter belongs to the same hospital.
- An **allocation-based fact source** (exposes `allocation_id`) is part of the contract for plugins without encounters,
  but is only built when a concrete use case exists. Version 1 implements encounter-based fact sources.
- **Scalar only:** at most one row per encounter and fact source, one value per dimension, one bucket per value, stable
  bucket keys, no SQL from plugins. Multi-valued dimensions come later as a contract of their own.
- **Uniqueness:** a fact table has a primary or unique key on `encounter_id`; this is checked automatically
  (`app:plugin:status --strict`). For a view the database cannot prove uniqueness; it rests on the construction of the
  view (a view over one table keyed by `encounter_id`, or joins on unique keys only), on review and on a contract test
  with duplicates. Counting distinct ids is no substitute.
- Several dimensions of one fact source share one join; different fact sources, also of different plugins, get one join
  each. Result, cases-per-hospital, cell, remainder and box-plot queries use the same population, filters and joins.

### 3. Privacy

- **Explorer:** keeps its architecture. Plugins supply dimension definitions and fact sources; the core builds every
  query and applies comparison rule, remainder check (ADR 058), cell rule and secondary suppression unchanged. No
  universal result object.
- **Widgets** return a **structured result**; the core checks it before display. Version 1 forms:

  | Form | The plugin returns |
  |---|---|
  | Single figure | value; cases per hospital |
  | Frequency distribution | per bucket: key, cases, contributing hospital ids; cases per hospital for the whole result; the buckets form one partition |
  | Ranking (added with #2844) | like a frequency distribution, for values that are known only at runtime, with the name of each value |
  | Statistic | median, Q1, Q3, named percentiles; valid observations per hospital |
  | Grouped statistic (added with #2844) | one statistic per bucket, for example a box plot by category; the buckets form one partition of the observations |

  For a `Shared` result the plugin also returns cases per hospital in all assignments of the same population, for the
  remainder check. The core computes shares and percentages, applies the rules and passes only released values to the
  template. A result whose required information is missing is withheld (fail closed). Multi-dimensional tables and
  arbitrary structures are not part of version 1. A form whose checks cannot be done reliably is not released for
  `Shared`.
- **Plugin pages** must use the core rules; the existing pure rule classes (`ComparisonPrivacyRule`, `CellSuppression`,
  `CellSuppressionReason`, `ScopePrivacyPolicy`, `CellSuppressionViewer`) are on the API list. No new privacy service.
  `plugin-api.md` states the difference: in core extension points the rules are enforced technically; on a plugin's own
  page they are only as correct as the counts the plugin supplies, secured by its tests and review.
- **Percentages:** the denominator is the analysed population. Hidden cells do not change it and nothing is renormalised
  to the visible categories; visible percentages may sum to less than 100 %. A derived value that would reveal a hidden
  value is hidden too. When values are hidden, a notice says so (for example: "Some values are hidden for privacy
  reasons. The percentages shown may therefore add up to less than 100 %."). This applies to the Explorer, widgets and
  other statistics.

### 4. Visibility and permissions

| Policy | Meaning |
|---|---|
| `OwnHospitals` | one or more hospitals for which the viewer holds every required permission |
| `Shared` | results that include further participating hospitals that released their data |

- During the pilot, encounter statistics are restricted to hospitals for which the viewer holds all required
  permissions (`OwnHospitals`). Multiple such hospitals may be evaluated together. Every contribution from encounter
  data uses `OwnHospitals`.
- A scope with at least one hospital without permission does not offer or render the contribution; the scope is never
  reduced. An empty scope or a scope without a resolvable hospital list never grants a contribution.
- One check point per host covers page, direct request, saved and public views, export, lazy frames and permissions that
  changed after saving. A request for a contribution it may not use is refused, not rewritten. Exception: a filter by
  a plugin dimension the viewer may not use is left out, like every inadmissible filter of the Analysis Explorer (section 8).
- **Per-plugin grants (amends ADR 028, in 0.5.0):** an encounter grant applies either to all plugins of the hospital,
  including plugins installed later, or to one plugin, identified by the stable plugin key that every plugin bundle declares (`PluginBundleInterface`;
  the same key is the prefix of the plugin's statistics keys). Actions (upload, review, view
  cases) are granted per plugin independently. The hospital's `STATISTICS` permission stays required. The core voter
  checks it; a contribution or page names its plugin. An analysis that uses several plugins needs the permission for every
  plugin and every hospital. The admin form states clearly when a grant covers all plugins. Grants of a removed plugin
  stay and apply again after a reinstallation.
- **Migration of existing grants:** existing grants become "all plugins", including plugins installed later. This is a
  deliberate decision: it keeps every current permission unchanged. The release notes tell the hospital managers, so that
  they can narrow grants to single plugins.
- **Plugin keys are permanent and unique.** A key is never changed and never reused by another plugin, because
  permissions, statistics keys, saved analyses and reinstallation depend on it. The core records each key with its
  Composer package when it first sees it and refuses a plugin whose key belongs to another package, so a new plugin can
  never inherit the permissions of an old one.
- The policy enum has these two cases; a later participation condition comes as an optional interface.

### 5. Missing data and analysed population

- A plugin dimension has a **value** or none. The core reads the value from the left joins. It is NULL when the fact row
  has no value or an unknown bucket, and also when there is no assigned encounter or no fact row. An analysis by the
  dimension leaves the allocation out in both cases and does not say which one applies (amended with #3270, before: two
  separate states `missing` and `unavailable`).
- Charts and tables show valid values. Above the result one line states the base: "**Data basis:** 3,500 of 10,000
  allocations (35.0 %) were included in this analysis." The total is the scope with its filters; the included
  population is the rows valid for every dimension of the analysis together. Privacy suppression is not missing data and
  does not change these numbers. The line itself passes the privacy rules.
- No per-dimension coverage breakdown in the regular Explorer. A data quality drawer with exclusion reasons and an
  optional plugin extension point comes after 1.0 as a compatible addition.
- Linkage coverage ("how many allocations are linked to an ED visit") is a plugin dimension of its own, one per
  plugin. An allocation counts as linked for a plugin only when its assigned encounter has a record of this plugin;
  an assigned encounter alone is not enough. Allocations that are not linked for the plugin are a regular bucket
  ("not linked"), not a missing value; otherwise the linkage rate would always be 100 %. Every allocation of the
  population is counted, so installing or using further plugins never changes the linkage rate of a plugin. For the
  ED visit plugin:

  | Allocation | ED visit linkage |
  |---|---|
  | no assigned encounter | not linked |
  | encounter with an ED visit | linked |
  | encounter with an inpatient stay only | not linked |
  | encounter with an ED visit and an inpatient stay | linked |

  These four cases are acceptance criteria.

### 6. Minimum counts

- Inside the application, figures of hospitals for which the viewer holds the required statistics and plugin
  permissions are shown exactly, down to a single case, also for several such hospitals together. Rules protect other
  hospitals: `ScopePrivacyPolicy` (3 hospitals, 2 foreign, 85 %, 10 cases per cell) and the catalog rule for
  cross-hospital catalog data (`CatalogPrivacyPolicy`, 10 cases, #2877). Plugins add no thresholds.
- The ED visit page and the MTS glossary drop "< 5" (#2876). The glossary counts only hospitals the viewer may see
  (administrators: all); it shows no cross-hospital data to other users, so the catalog rule does not apply to it.
  `MtsCount` uses the catalog constant today; #2876 lands before or with #2877.
- Means, medians and percentiles are judged by their valid observations and the hospitals of these observations (#2869
  for the core, #2862 for the Explorer box plot).
- Display of released statistics: n = 0 "no data", n = 1 the single value, n ≥ 2 the regular statistic where it can be
  computed; n is always shown, except on a KPI card, which shows only its value (changed with #2844) and
  the quartiles of a median (#3326).
- This is re-examined if the permission model changes fundamentally.

### 7. Exports and external data release

- An internal export by an authorised user follows the permissions and rules of the analysis it comes from. A value
  allowed in the application is allowed in its export; exporting adds no threshold.
- Data for external recipients is released only through the board's formal request, review and approval process
  (data extract requests, #1635), with its rules on privacy, protection against re-identification and the intended use.
  An internal export gives no right to pass data on. This ADR adds no export or release system.

### 8. Saved analyses

Saved views are dynamic configurations, executed with the current data and the installed definitions; definitions are
not versioned. Keys stay stable; changes that alter figures follow the `statistics-impact` rules and the plugin
changelog. Saved configurations are validated on load: a missing dimension, bucket or data source on an axis or metric
gives an understandable error, the stored configuration stays unchanged and works again when the precondition is back,
and the view cannot be saved while it is invalid. An inadmissible filter is left out without a notice (amended with #2845,
before: never dropped silently): the drawer does not offer it, the active filters do not list it and the CSV export leaves
it out as well. The view then shows all cases of its scope and period, also when its title names the filter. Reproducibility of historic
results comes later through documented analysis exports.

### 9. Lifecycle, performance and validation

- Fact sources are plugin objects from plugin migrations. The core creates no permanent database object that depends on
  an optional plugin. After a removal the fact source stays with the plugin data (ADR 057), its dimensions are not
  registered, saved views using them are invalid and work again after a reinstallation; the purge (#2752) removes it.
- Version 1 adds no cache. The overview loads one lazy frame per widget provider; each widget in it is checked on its
  own for availability, permission and privacy. A failing widget or provider is logged and replaced by a placeholder;
  the rest of the overview stays. A failed privacy check never shows an unchecked result.
- Definitions are validated when the container is built (keys, prefixes, core overrides, buckets, data sources, names,
  policy, plugin key, privacy information). Database checks run in `app:plugin:status --strict` after the migrations.
  Errors name the plugin, the definition and the problem.

### 10. Later sharing of encounter data

After the pilot a separate ADR works out participation: an active decision per hospital and schema, off by default,
never switched on by an update or installation, decided by authorised persons, reciprocal, logged and revocable; only
released data enters a result; all core rules apply; asked when a person first wants a cross-hospital function; declining
does not affect own analyses; later also in the hospital settings. The architecture keeps access, population and
publication apart; no interface is built now.

### 11. Versioning

The compatibility promise and versioning rules are in ADR 057 and the compatibility policy (#2667): plugin API
contracts are backward compatible within a major version from 1.0.0; the public application parts from application
1.0.0. The contracts of this ADR belong to the plugin API. During 0.5.0 the API stays 1.0.0.

### 12. Scope of 0.5.0

Target date 31.12.2026. Mandatory for 1.0.0: string keys in contracts, core and plugin dimensions through the same
definitions, encounter-based fact sources, combinations of core and plugin dimensions, of two dimensions of one plugin
and of different plugins, plugin dimensions as filters, the privacy rules of section 3, both policies, per-plugin grants,
the data basis line, validation of saved views, removal and reinstallation, widgets with structured results, validation
and contract tests, use by the test bundle and the ED visit plugin. What cannot be finished by then and can be added
without a break is decided item by item and comes with API 1.1 or later. If the stability of the 1.0.0 contracts is at
risk, the maintainer decides early.

Acceptance: six research questions (MTS category by urgency; admission by age group; waiting-time class by MTS category;
urgency of admitted patients only as plugin filter; linkage coverage with "not linked" as a visible bucket, a rate
below 100 % in the fixture and the four cases of section 5; MTS category by length-of-stay class across two
plugins) and negative tests (missing permission, mixed and empty scope, per-plugin grant, invalid saved view, privacy
suppression, removed plugin, plugin key taken by another package), as automated tests on a small synthetic fixture.

## Risks

- **Effort against the date.** Mitigated by building the contracts first and deciding late items individually.
- **Population drift between queries.** Mitigated by one join helper for all queries and tests comparing result, cell
  and remainder counts.
- **View fact source not unique.** Not provable by the database; mitigated by construction rules, review and a contract
  test.
- **Visibility mistakes.** Mitigated by one check point per host and negative tests for every entry point.
- **Grant migration.** Existing grants become "all plugins"; a test covers the migration, the release notes inform the
  hospital managers.
- **Plugin key reuse.** Prevented by the core's record of key and package.

## Consequences

**Positive:** plugins add dimensions, filters and widgets without core changes; the core enforces privacy for plugin
figures in its extension points; matching stays in one place; one minimum-count rule for the whole application;
permissions can be limited per plugin from the start.

**Negative:** many Explorer files change; plugin pages follow the privacy rules by convention and tests only; the ED
visit page and the MTS glossary show counts of 1 to 4; some medians shown today are hidden after #2869; the grant model
and its admin form become more complex.

## Alternatives

- **Fact sources keyed by allocation and reading the plugin's match table:** rejected; plugins would decide what a valid
  assignment is, and core changes to matching would break plugin views.
- **A plugin-callable privacy service as main mechanism:** rejected; it cannot check the counts it receives.
- **Widget results with hospital ids only:** rejected; the 85 % rule and the remainder check need counts per hospital.
- **Renormalising percentages to the visible categories:** rejected; it changes the population and can reveal hidden
  values.
- **Coverage per dimension in the Explorer:** deferred to the data quality drawer.
- **Per-schema grants later:** rejected; per-plugin grants come now, before a second clinical plugin exists.
- **Plugins pass SQL; value objects for keys; versioned definitions; one lazy frame per widget; a third policy case:** rejected.

## References

- Amends [057](057-plugins-as-separate-packages.md), [028](028-encounter-access-grants.md) (several own hospitals,
  per-plugin grants), [012](012-explore-data-catalog.md) (catalog rule for cross-hospital data, 10 cases); uses
  [058](058-differencing-between-published-results.md); [../plugin-api.md](../plugin-api.md),
  [../extension-points.md](../extension-points.md)
- Issues #1635, #2667, #2752, #2790, #2836, #2843, #2844, #2845, #2846, #2849, #2862, #2868, #2869, #2873, #2876, #2877,
  #2882, #2885, #2887
