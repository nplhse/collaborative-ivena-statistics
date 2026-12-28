# ADR 060: Saved Explorer views on public pages

**Status:** accepted (2026-12-23). Issue: #1801.

## Context

Public pages shall show a few basic statistics, for example the development of the allocations or the age distribution by
sex. Until now, visitors without an account saw only totals. This is the first surface that shows broken-down statistics
without sign-in.

The maintainer sets the statistics up once. The figures shall then grow with the data, without a manual step. The charts
shall be configurable, including scope and period.

Facts that shape the decision:

- The Analysis Explorer already stores configurable views and applies the comparison rule, the small-cell rule and the
  remainder check (ADR 058). For a viewer without hospitals the rules are the strictest.
- Administrators are exempt from these rules in the Explorer.
- For a viewer who may not use a scope, the Explorer replaces it by all allocations.
- System views can change with a release.

## Decision

1. **A page shows a saved Explorer view.** There is no query of its own per chart. The page stores a reference to the view,
   so a changed view changes the page.
2. **Only public views saved by users.** System views serve as templates. `PublicAnalysisPolicy` lists what else is not
   allowed: own or single hospitals, breakdowns by hospital, state or dispatch area, reference comparisons, plugin data,
   and, for now, filters.
3. **Every result is computed as a guest,** whoever opens the page.
4. **A view is shown as it was saved or not at all.** When the Explorer would replace the scope, the period, an axis or a
   metric, the page shows nothing.
5. **Results are stored and refreshed weekly.** A scheduled job computes all statistics on published pages again every
   Saturday morning. Between two runs, only a view without a stored result is computed. The results are kept in a cache pool
   for 8 days, one day longer than the rhythm. There is no table for them.

## Options considered

- **Snapshot released by an administrator** (first plan of #1801). Rejected: the figures become outdated unless somebody
  remembers to release them.
- **Live computation.** Rejected: more load by visitors, and every import would be visible at once.
- **Monthly refresh.** It mixes the imports of more hospitals, but the figures are up to a month old. The maintainer chose
  the weekly rhythm.
- **A copy of the configuration in the page.** Rejected: a corrected view would not reach the page. Whoever wants to be
  independent of another user saves the view under their own name.

## Residual risks

These risks are accepted:

- **Different data states** (see ADR 058). Two results before and after an import can be compared. On a local copy of the
  production data, all 349 imports since 2025 ran from Monday to Friday, and in 17 of 34 weeks with imports only one hospital
  imported. The difference does not name the hospital. In a dispatch area or a cohort it is easier to guess.
- **No check by a person.** New figures are public without a review. The privacy rules do not detect a wrong import.
- **Combination of several blocks.** Whether hidden values can be derived from several statistics is not checked.
- **Lost cache.** After a release or a cleared cache, results are computed again outside the weekly rhythm.

## Consequences

- Content reads only the classes in `AnalysisExplorer/Application/PublicAnalysis/`. Deptrac has a layer for them. They are
  not part of the plugin API.
- Services that keep case counts for one request have to be resettable, because the refresh runs in a long-running worker.
  Otherwise the privacy rules would check an older data state.
