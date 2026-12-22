# ADR 012: Explore data catalog

**Status:** accepted

## Context

Allocation Explore (`/explore`) grew into many list pages for reference objects (indications, departments, infections, geography, …) while only a few types had detail pages — and those details were inconsistent (full case file for Allocation, audit skeleton for Secondary Transport, hospital master data without coverage metrics).

Separately, Statistics ships an **Analysis Explorer** under `/statistics/analysis/*`. Both use the word “Explore”, but they solve different jobs: browsing and defining reference objects versus interactive analysis.

We needed a shared product and technical model for a scientific **data catalog** inside Allocation Explore: stable detail pages, coverage metrics, deep links into lists/analysis, and navigation that scales as more reference types gain details — without inventing a parallel domain model.

## Decision

1. **Catalog is presentation over existing entities.** Do **not** introduce Doctrine “catalog” entities or a polymorphic metadata table up front. Reuse Allocation reference entities (`IndicationNormalized`, `DispatchArea`, …). Shared building blocks are DTOs, query objects, Twig partials, and factories (`CatalogCoverage`, `CatalogAction`, `CatalogCoverageQuery`, `catalog/_detail.html.twig`, …).

2. **Public UUID for all catalog detail routes.** Every entity reachable via an Explore catalog show page uses `HasPublicId` (UUID v4). Detail routes take `{publicId}` only — no integer IDs in URLs. Enums and glossary dimensions stay on stable codes, not UUIDs. Rollout follows the existing backfill pattern ([explore-public-ids.md](../../04-features/allocation/explore-public-ids.md)).

3. **Two Explore products stay separate.** Allocation Explore owns the catalog. Analysis Explorer remains in Statistics and is linked via filter deep links; it is not merged into `/explore`.

4. **Page types by object class:**
   - **Reference catalog detail** — normalized indications, groups, departments, specialities, assignments, occasions, infections, secondary transports, states, dispatch areas
   - **Glossary / definition pages** — enum-like classifications (urgency, transport type, hospital profile enums, clinical indicator groups)
   - **Special case files** — Allocation and MCI Case keep their existing show pages; they are not forced into the reference catalog layout
   - **Deferred enrichment** — Hospital catalog modules (coverage, actions, year drill-downs) now follow the same cross-reference hierarchy as other catalog details; Allocation case files stay a special layout
   - **No separate “Landkreis” object** — `DispatchArea` is the geographic catalog object; UI labels that say “Landkreis” refer to the same concept

5. **Coverage metrics and privacy.** Catalog KPIs aggregate from `allocation_stats_projection` for the collaborative Explore scope ([ADR 011](011-collaborative-explore-allocation-visibility.md)). Apply small-cell suppression when allocation counts fall below `CatalogPrivacyPolicy::MIN_ALLOCATIONS`: 10 cases, the cell minimum of the statistics (raised from 5 with #2877).

6. **Descriptions stay optional and light.** Catalog detail pages do **not** render a dedicated description card or auto-generated fallback text. Prefer entity fields (`note`, `description`) in basic info when editorial content exists, and i18n for glossary term definitions. Introduce a shared `catalog_entry` store only if several types prove the same editorial workflow.

7. **Information architecture.** Explore navigation (since [ADR 035](035-navigation-tree-and-contextual-sidebar.md) the explore sidebar) and hub use the same domain groups and order: Overview → Cases → Organisation → Klinikstruktur (structure) → Merkmale (features) → Glossary (classifications). Reference lists such as infections and secondary transports live under Merkmale, not under the glossary. The glossary has since moved to the help section ([ADR 042](042-glossary-and-data-catalog-in-help.md)).

## Amendment (December 2026, ADR 059, #2889): scope of the small-cell rule

The small-cell rule of point 5 covers cross-hospital catalog data. Inside the application, figures of the viewer's
own hospitals are shown exactly, down to a single case; small-cell and comparison rules protect other hospitals
(ADR 059, section 6). The minimum of the catalog rule is 10 cases (point 5, #2877).

## Amendment (December 2026, #2922): totals that give hidden entries away

Each coverage passing the rule of point 5 on its own is not enough: a shown total minus its shown entries gives the
hidden ones away (an indication group minus its members, all allocations minus the shown dispatch areas). The catalog
therefore hides entries complementarily, as it does for the years of one coverage (#2796): while what a shown total
holds beyond its shown entries fails the rule, the smallest shown entry of that total is hidden as well. The totals
are all allocations (for the dimensions that every allocation has), the indication groups, and the states and
specialities for the dispatch areas and departments that lie completely within them.

The same holds for the years of such a total: a year of an indication group, state or speciality minus the years its
members show gives the hidden years of the members away. That year of the total is hidden as well while the difference
fails the rule, and the rule of #2796 then runs over the years of the total as before.

Not covered, and accepted:

- **Hospitals.** A viewer with View permission on all hospitals but one could work out the remaining hospital's
  count from the total. The hospital page shows the figures of a permitted hospital exactly on purpose (amendment
  above), so it takes no part in the rule.
- **Dimensions an allocation may lack** (indication, infection, occasion, secondary transport). All allocations minus
  their shown entries also holds the allocations without an entry, which the catalog does not show; only the
  indication groups count as totals there.
- **Years combined with a member's total.** The years are checked one at a time. A member that hides some of its
  years still shows its total, so the sum of its hidden years is known. When the total's year minus the other members
  passes the rule, a viewer can still work out the member's hidden year from that sum: for example a member with 31
  allocations that shows only 2025 (15), whose group shows 2024. Closing this would hide every year of a total that its
  members do not explain completely, which hides most years of groups and states with one small member. What a viewer
  learns is one member's count in one year over all hospitals, without the hospitals, and only after combining three
  pages; the usefulness of the year lists weighs more.
- **Yearly totals of all allocations.** The catalog shows no share per year, so the number of all allocations in a year
  cannot be read from it, and no rule is needed for it.

## Consequences

**Positive:**

- One reusable show pattern for many reference types
- Stable, opaque detail URLs aligned with existing Explore resources
- Clear split between case files, reference catalog, and classification glossary
- Navigation stays usable as the catalog grows
- Privacy-aware coverage without inventing a second tenant model for Explore

**Negative / follow-ups:**

- Allocation and Hospital shows remain intentionally uneven: Hospitals gained catalog actions and year drill-downs; Allocation case files stay a dense case layout without Insights shortcuts
- Public-ID backfill must complete before detail pages resolve for older rows
- Geo orientation maps stay regional (e.g. Hessen pilot) until licence and coverage are clear nationwide
- Indication review (`IndicationRaw`) stays a workflow, not a public catalog entry

## Alternatives

- **Polymorphic `catalog_entry` entity from day one** — rejected; premature abstraction and dual source of truth for names/descriptions
- **Generic `/explore/catalog/{type}/{id}` router** — rejected for now; type-specific routes keep controllers and voters simple
- **Merge Analysis Explorer into Allocation Explore** — rejected; different bounded context, authz, and UX
- **Per-hospital scoped catalog KPIs** — rejected; conflicts with collaborative Explore (ADR 011); suppress small cells instead
- **Separate Landkreis entity** — rejected; synonym of DispatchArea in this domain

## References

- [011-collaborative-explore-allocation-visibility.md](011-collaborative-explore-allocation-visibility.md)
- [../../04-features/allocation/explore-public-ids.md](../../04-features/allocation/explore-public-ids.md)
- [../../04-features/allocation/indication-normalization.md](../../04-features/allocation/indication-normalization.md)
- `src/Allocation/Application/Explore/Catalog/`
- `src/Allocation/Infrastructure/Query/Catalog/`
- `src/Allocation/UI/Twig/templates/catalog/`
- `src/Allocation/Infrastructure/Navigation/AllocationNavigationProvider.php` (explore sidebar, ADR 035)
