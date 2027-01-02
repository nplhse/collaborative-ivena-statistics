# Glossary

**Audience:** Developers adding or changing classification pages in the help section.

The glossary (`/help/glossary`, `ROLE_USER`: every registered user since #1541) holds definition pages for enum-like
classifications ([ADR 012](../../02-architecture/decisions/012-explore-data-catalog.md), page type
"Glossary / definition pages"). Pages are addressed by stable codes, never by database ids, and show
definitions. The MTS page adds counts for users with encounter access. The released URLs under
`/explore/glossary` redirected until v0.3 and answer 404 since v0.4-beta (#1530).

## Pages

| Page | Route | Owner | Source |
|---|---|---|---|
| Urgency, transport type, hospital classifications, clinical indicators | `app_help_glossary_show` (`/help/glossary/{slug}`) | Allocation | `CatalogGlossaryFactory`, `CatalogGlossarySlug` |
| Manchester Triage System (MTS): categories, presentation diagrams, indicators | `app_help_glossary_mts`, `app_help_glossary_mts_diagram` | Encounter | `MtsCatalog`, `MtsCategory` ([encounter README](https://github.com/nplhse/cois-ed-visit/blob/main/docs/mts-glossary.md)) |

## Links to the data catalog

A catalog variable whose values a glossary page defines names that page with a `GlossaryReference`
([data-catalog.md](data-catalog.md), #1507). The variable shows "Definitions in the glossary"; the glossary
page shows "Stored as" with the visible variables per section. Sections that variables point to carry a
`key` (`CatalogGlossarySection::$key`, e.g. `tier`), which is the anchor of the section. Pages of other
contexts do the same: the MTS glossary (ed-visit plugin) has the sections `categories`, `diagrams` and
`indicators`, named by the triage and retriage variables of `ed_visit`, and renders the shared partial
`@Allocation/glossary/_catalog_usages.html.twig`. Only visible variables are listed, so a user without
encounter access sees no "Stored as" on the MTS page. Users without `ROLE_PARTICIPANT` may open the glossary but
not the data catalog, so they see no "Stored as" at all (`DataCatalog::glossaryUsages()` returns nothing for them),
and the clinical indicator page hides its filters into the Explore allocation list (#1541).

## Links from the statistics

The statistics filter drawer (`@Statistics/_filter_drawer.html.twig`) links to the definitions (#1531): urgency to
`/help/glossary/urgency`, the clinical care section to `/help/glossary/clinical-indicators`, and, for
`ROLE_PARTICIPANT` only, the bottom of the drawer to the data catalog object `allocation`. The links check the role
of the target's access rule with `is_granted()` and open in a new tab, so the drawer keeps its state. Links from the
dimensions of the analysis explorer follow once the explorer dimensions of #2845 are in `develop`.

## Pages of other contexts

Other contexts add an entry to the glossary hub through `CatalogGlossaryEntryProviderInterface`
([extension points](../../02-architecture/extension-points.md#explore-glossary-entries)) and serve the
page on their own routes and templates, so Allocation does not depend on them. Rules for such pages:

- Route names start with `app_help_glossary_` and paths with `/help/glossary/`, so the
  `^/help/glossary(/|$)` access rule (`ROLE_USER`) applies
  ([ADR 042](../../02-architecture/decisions/042-glossary-and-data-catalog-in-help.md)).
- The entry names its route, and in `detailRoutes` the routes of further pages (for example a diagram);
  the glossary entry of the navigation tree claims all of them
  ([ADR 035](../../02-architecture/decisions/035-navigation-tree-and-contextual-sidebar.md): exact route
  names, no prefix matching).
- The page extends `@Shared/_layout_vertical.html.twig` without a sidebar and starts its breadcrumb with
  `help_breadcrumbs()`, followed by Glossary → page.
- Definitions are for every registered user (#1541). Do not link to pages that need another role without checking
  it (see "Links to the data catalog"). Counts from data are optional, follow the access rules of the
  owning context and use small-cell suppression with `CatalogPrivacyPolicy` (#1860, #2877): a coverage, and each year of
  its heatmap, needs `MIN_ALLOCATIONS` (10, the cell minimum of the statistics) cases from `MIN_HOSPITALS` (3) hospitals, and no hospital may hold more
  than `MAX_HOSPITAL_SHARE_PERCENT` (85 %) of them. A suppressed coverage shows the notice instead of its metrics; a
  suppressed year keeps its presence but not its count, and does not set the heatmap scale. The years add up to the
  shown count, so the hidden years are checked together as one cell (hospitals united); while they fail the rule, the
  smallest shown year is hidden as well (#2796). The same holds between the entries of a dimension and a shown total
  that contains them completely (#2922, `CatalogComplementarySuppression`, `CatalogHiddenEntriesQuery`): all
  allocations for the dimensions that every allocation has (assignment, department, dispatch area, speciality,
  state), each indication group for its member indications, each state for the dispatch areas whose allocations all
  lie in it, and each speciality for the departments whose allocations all have it. What a shown total holds beyond
  its shown entries is checked as one cell; while it fails the rule, the smallest shown entry of the total is hidden
  as well, until no total gives a hidden entry away. Which entries lie within a state or speciality is read from the
  allocations, not from the reference data. A year on the page of an indication group, state or speciality is hidden
  as well when that year minus the years its members show fails the rule. The rule runs after the cache, on every
  request. The hospital page is
  exempt: it describes one hospital on purpose, behind the View permission. Without View it shows only the years
  with data, without counts, share or the exact first and last date (#2823).
