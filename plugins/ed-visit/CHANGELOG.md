# Changelog

All notable changes to the ED visit plugin are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/). The plugin follows
[Semantic Versioning](https://semver.org/spec/v2.0.0.html); its first release is `v0.1.0` (ADR 057).

## [Unreleased]

### Added

- Dimensions of the ED visit in the Analysis Explorer: MTS category and diagram, case status, disposition, care level,
  time from admission to physician contact and physician contact within the MTS target time. Needs the new migration,
  which adds the view `ed_visit_facts` (#2845).
- Cards on the statistics overview: mean time to physician contact, MTS categories, arrival mode, the ten most frequent
  MTS indicators and a box plot of the time from the first physician contact to the discharge (#2844).
- The synthetic ED visits have an MTS indicator (#2844).
- The data coverage on the ED visit page shows all stored visits per month and lists the months without visits as possible
  gaps, in the common display of the application (#3247).

- A migration creates the 15 tables that so far only the application created (visits, matches, MTS catalog, plausibility,
  validation samples, suspected duplicates) with their reference data when they are missing. It changes nothing in a
  database that has them (#2758).

### Changed

- The plugin adds its synthetic ED visits through the event `SampleDataGenerated` of the application, also to an existing
  demo with `app:fixtures:load-plugins`. They cover the last twelve months instead of three and, depending on the
  fixture profile, one to three hospitals, and they are matched with the allocations. The fixture group `encounters` is
  gone (#2757).
- The plugin is a standalone Composer package with its own `phpunit.dist.xml`, PHPStan and PHP-CS-Fixer configuration
  and `Makefile`, still inside the application repository (#2464).
- Texts are in the translation domain `EdVisit` (#2464).
- Configuration tree `ed_visit:` with the parameters `ed_visit.*` (#2464).
- The documentation of the plugin is in `docs/`, moved from the application docs (#2464).
- The ED visit page and the MTS glossary show counts from 1 to 4 exactly, with their share and in the charts, instead
  of `< 5`. Median and box plot need one valid duration, the IQR two (#2876).
- The process time cards on the ED visit page show the mean instead of the median with IQR and n, like the card on the
  statistics overview. The tab "Process times" keeps median, IQR and n (#3285).
- Screen readers can reach the box plots under their translated name. The tooltip of the box plot on the statistics overview
  names the MTS category (#3306).
- The box plots show the unit once below the time axis, so the labels no longer overlap in a narrow chart (#3307).
- Every empty list and page offers a next step, for example to change the period or to go back to the overview (#3163).

### Fixed

- The tooltips of the box plots in the tab "Process times" name the 10th and the 90th percentile. They called them minimum
  and maximum before. They also name the MTS category and the unit (#3339).
- Empty tables of the ED match review no longer mention a search that the page does not have (#3296).
- Screen readers skip the share bars on the ED visit page. The category and the share are next to the bars as text (#3333).
- The value axes of the charts on the ED visit page have the thousands separator of the page language (#3452).
- `app:encounter:curation:import` without `--user` records the first active administrator as actor. It no longer needs a
  user named `admin` (#3489).

### Removed

- `legacy-class-aliases.php`: no release contained the old message class name (#2464).
- `MtsCount` and the dependency on `CatalogPrivacyPolicy` of the core (#2876).
