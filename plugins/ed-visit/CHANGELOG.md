# Changelog

All notable changes to the ED visit plugin are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/). The plugin follows
[Semantic Versioning](https://semver.org/spec/v2.0.0.html); its first release is `v0.1.0` (ADR 057).

## [Unreleased]

### Changed

- The plugin is a standalone Composer package with its own `phpunit.dist.xml`, PHPStan and PHP-CS-Fixer configuration
  and `Makefile`, still inside the application repository (#2464).
- Texts are in the translation domain `EdVisit` (#2464).
- Configuration tree `ed_visit:` with the parameters `ed_visit.*` (#2464).
- The documentation of the plugin is in `docs/`, moved from the application docs (#2464).

### Removed

- `legacy-class-aliases.php`: no release contained the old message class name (#2464).
