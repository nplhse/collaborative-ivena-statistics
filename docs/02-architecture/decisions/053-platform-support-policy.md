# ADR 053: Platform support policy for 1.0

**Status:** accepted

## Context

Until v0.4-beta the platform versions were chosen when the project started and were raised when something forced it:
a security fix, a Dependabot pull request that moved some Symfony packages to the next minor version (#2479), or a
deprecation that showed up in production logs (#1738). 1.0 needs a stated policy for which versions the application
supports and how they are kept current, so that upgrades are planned work and not a reaction (#1750).

The situation at the end of 2026:

- **PHP.** Production on Uberspace runs PHP 8.4, which leaves active support at the end of December 2026 and gets
  security fixes until the end of 2028. Uberspace also offers PHP 8.5 (active support until the end of 2027). PHP 8.6
  was released in November 2026; not all dependencies declare support for it yet.
- **Symfony.** The application is on Symfony 8.1, 8.2 is stable. Symfony releases a minor version every six months;
  8.4 (November 2027) is the next long-term support (LTS) release.
- **PostgreSQL.** Production runs PostgreSQL 18, which is supported until November 2030. The hosting offers no choice
  of the major version. PostgreSQL 19 was released in November 2026. PostgreSQL publishes one major version a year and
  minor releases about every three months; each major version is supported for five years.
- **Frontend and images.** Dependabot covers Composer, npm and GitHub Actions. It does not cover the packages in
  `importmap.php` or the Docker images in `compose.yaml`; those are updated by hand.

Every version that runs in CI costs time on each pull request, and the database test job is the slow part. The policy
has to keep that in proportion.

## Decision

The versions themselves stay where the tools read them: `composer.json`, `package.json`, `compose.yaml` and the
workflows in `.github/workflows/`. This ADR records the rules; it repeats no version numbers that would have to be
kept in step.

1. **PHP: a minimum, a production target and the next version.**
   - The minimum is the `php` constraint in `composer.json`. `config.platform.php` in `composer.json` is set to the
     minimum, so that `composer update` resolves a lock file that installs on every supported version, whatever PHP
     runs locally. Features of newer PHP versions can only be used once the minimum allows them.
   - The production target for 1.0 is PHP 8.5, and it is also the minimum for 1.0. v0.5-beta is the last beta
     release before the release candidate, so it raises the minimum from 8.4 to 8.5; the platform does not change
     during the release candidate phase. Production has to switch to 8.5 before v0.5-beta is deployed; the switch is
     a step in [upgrading.md](../../05-operations/upgrading.md).
   - Later, the minimum is raised in a planned minor release, never in a patch release: when a dependency requires it,
     or when the version is about to lose security support. Production runs the new minimum before that release is
     deployed.
   - Local development uses a supported version, at least the minimum.
2. **CI: required versions on every pull request, the next versions on a schedule.**
   - The test jobs run on every pull request on the minimum and the production target, both required. Lint and static
     analysis run once, on the production target.
   - The next PHP version and the newest PostgreSQL major version run in a separate workflow once a week and on demand,
     not on every pull request, and do not block merging. Their failures are tracked as issues. A next version becomes
     required when the dependencies declare support for it and it becomes the production target or the minimum.
   - When the minimum and the production target are the same version, as with 8.5 for 1.0, one PHP version is
     required. The next version (8.6) joins the required set as soon as the dependencies support it.
3. **Symfony: every minor version up to 8.4 LTS, then the LTS.**
   - The application follows the Symfony minor releases until 8.4 LTS and then stays on 8.4. A later minor or major
     version is adopted only for a concrete benefit and is decided in its own issue.
   - Each minor upgrade is a task of its own: it raises all framework packages and `extra.symfony.require` together,
     follows the upgrade notes and runs the complete test suite
     ([development-workflow.md](../../03-development/development-workflow.md#dependencies-and-platform-versions)).
   - Dependabot brings patch releases of the current minor version, but no new minor version of the framework
     packages: Dependabot raises packages one by one, which mixed 8.1 and 8.2 constraints before (#2479). Its
     `ignore` entry for `symfony/*` blocks every version from the next minor on (on 8.2: `>= 8.3`). Each minor upgrade
     moves it up one minor in the same change; the upgrade to 8.4 LTS sets it to `>= 8.5`, where it stays.
   - Packages with their own version line (Symfony UX, `symfony/maker-bundle`, `symfony/monolog-bundle`, polyfills)
     follow their own releases.
4. **PostgreSQL: the production major version everywhere.**
   - Production stays on its major version while it is supported and while the hosting does not offer another one.
     A move to a new major version comes at the earliest with its x.2 release and is planned in its own issue. The
     procedure: [backup-restore.md](../../05-operations/backup-restore.md#upgrading-the-postgresql-major-version).
   - The local Docker setup (`compose.yaml`) and the required CI jobs use the production major version. The newest
     major version runs in the weekly workflow (rule 2).
5. **Node, frontend packages and Docker images: detected automatically, applied by pull request.**
   - CI and the `engines` field in `package.json` use the active Node LTS.
   - New versions of Composer, npm, importmap packages, GitHub Actions and Docker images are detected automatically
     and arrive as pull requests into `develop` or as an issue. Dependabot covers the Docker images in the compose
     files; for `importmap.php`, which it cannot read, a scheduled check reports them in an issue (#1749, #2466).
   - Patch updates are applied through those pull requests. A new minor or major version that needs code or
     configuration changes is an issue of its own, as for every dependency.

## Consequences

**Positive:**

- Upgrades are planned in advance: the move to PHP 8.5 before the end of 8.4 active support and the Symfony minor
  versions up to 8.4 LTS each have a place in the roadmap.
- The lock file installs on every supported PHP version, and production can switch PHP versions without a new
  dependency resolution.
- CI time per pull request stays at one PHP version until 8.6 is supported; the next versions cost one run a week.

**Negative:**

- With `config.platform.php` on the minimum, newer dependency releases that require a higher PHP version are held back
  until the minimum is raised.
- v0.5-beta needs a production change on Uberspace (PHP 8.5) before it is deployed, and local setups have to move to
  8.5 as well. Hotfixes for v0.4 on `main` stay on 8.4 until then.
- Problems with the next PHP or PostgreSQL version show up up to a week late, and only when somebody follows up on the
  weekly run.
- A scheduled workflow runs on the default branch `main` unless it checks out another branch explicitly; the weekly
  workflow has to test `develop` to find problems before a release.

## Alternatives

1. **Test every supported version on every pull request.** The most complete signal, but it multiplies the slow
   database job without finding more problems than a weekly run of the next versions.
2. **Lock dependencies for the production PHP version** (`config.platform.php` on the production target). It allows
   newer dependency releases, but the lock file can then fail to install on the minimum, and the required CI job on
   the minimum would break.
3. **Follow every Symfony minor release after 8.4.** Keeps the application on the newest features, but costs an
   upgrade every six months with no long-term support in between.
4. **Upgrade PostgreSQL whenever a new major version is released.** Not possible on the current hosting, and a new
   major version brings more risk than benefit in its first releases.

## Related

- #1750 (this policy), #654 (Symfony 8.2), #1744 (PHP versions in CI), #1745 (PostgreSQL 19 in CI), #1746
  (deprecations before Symfony 8.4 LTS), #1749 and #2466 (update checks for importmap and Docker images)
- [development-workflow.md: dependencies and platform versions](../../03-development/development-workflow.md#dependencies-and-platform-versions)
- [deployment.md: prerequisites](../../05-operations/deployment.md#prerequisites)
