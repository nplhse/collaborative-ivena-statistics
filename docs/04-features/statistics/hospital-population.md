# Hospital population dashboard

The Hospital Population submodule provides an overview of participating hospitals: participation geography, structural coverage, bed statistics, and allocation volumes.

Routes (`app_stats_hospital_population`):

- `GET /statistics/hospital-population` (default: Participation)
- `GET /statistics/hospital-population/participation`
- `GET /statistics/hospital-population/coverage`
- `GET /statistics/hospital-population/beds`
- `GET /statistics/hospital-population/allocations`

`GET /statistics/hospital-population/characteristics` redirects to `/beds`.

Secondary navigation uses in-page tabs. The statistics sidebar entry **Hospitals** stays a single entry without children.

## Sections

| Section | Analytical question | Content |
|---------|---------------------|---------|
| Participation | Who participates, and where? | KPIs (hospitals, participants, represented dispatch areas, coverage), regional table, map |
| Coverage | How representative is the participating sample? | 1D representativity tables (tier, size, location, state) and coverage cross-tables (location×tier, size×tier) |
| Beds | How are hospitals distributed by bed capacity? | Beds descriptive matrix, bed box plots by tier and location |
| Allocations | How are allocation volumes distributed? | Allocation bar charts and cross-tables |

Each section loads independently. Allocation counts are queried only for Allocations. Map payload is built only for Participation; chart payloads only for Beds or Allocations.

The names of the categories (size, location, tier) come from `HospitalCategoryLabels` in the language of the page; tables,
charts and the map tooltip use the same names. A hospital without a tier is "Unknown".

## Scope

Unlike most statistics pages, this dashboard does **not** use `StatisticsFilter`. It calls `HospitalPopulationDashboardService` without a scope filter.

## Small cells (#2519)

The Allocations tab shows allocation volumes of hospitals, so it applies the hospital rule of the small-cell rule
(#1858) for viewers who are not administrators (`CellSuppressionViewer`): a group of the bar charts or a cell of the
cross tables needs at least three hospitals, at least two of them foreign; groups and cells that contain only the
viewer's own hospitals, and empty cells, are shown. The groups of a dimension and the cells of a cross-table row or
column add up to a total, so a single hidden value hides a second one ("hidden"). Hidden values show "< 3 hospitals" or
"hidden" instead of the total, share, hospital count, mean and median; charts leave a gap with the text in the
tooltip, and the page explains the texts below the tables. The population and the shares of the shown cells do not
change. Details: [statistics-filter-and-scope.md](statistics-filter-and-scope.md#small-cells-1858).

The other tabs count hospitals (population, participants, coverage) and describe their beds; they show no
allocation volumes and do not apply the rule.

## Data sources

- `GetHospitalPopulationQuery`
- `GetHospitalIdsWithAllocationsQuery`
- `GetAllocationCountsPerHospitalQuery` (Allocations only)
- `HospitalPopulationSnapshotEnricher`

## Frontend

Stimulus controllers:

- `hospital-population-charts_controller.js` (Beds, Allocations)
- `hospital-population-map_controller.js` (Participation)
- `hospital-population-regional-table_controller.js` (Participation)

Map keys are dispatch area ids, shared with Case Flow; the shapes come from `GET /statistics/geo/dispatch-areas.geojson` (ADR 041).

## Related

- [case-flow.md](case-flow.md)
- [../../03-development/frontend.md](../../03-development/frontend.md)
