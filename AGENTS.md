# AGENTS.md

Instructions for coding agents working in this repository. People follow the same rules
through [CONTRIBUTING.md](CONTRIBUTING.md). Facts live in [`docs/`](docs/README.md); this file only
says where to look and what to check. If this file and `docs/` disagree, say so.

## Project

Collaborative IVENA Statistics: a Symfony monolith that imports pseudonymised EMS allocation exports
(IVENA eHealth) from participating hospitals and turns them into statistics for comparison and
research. Real clinical data is never part of the repository; local work uses synthetic fixtures.

- Code is organised by bounded context under `src/{Context}/{UI,Application,Domain,Infrastructure}`,
  tests mirror it under `tests/{Context}/{Unit,Integration,Functional}`. Context list and
  responsibilities: [bounded-contexts.md](docs/02-architecture/bounded-contexts.md).
- Versions come from `composer.json`, `package.json` and `compose.yaml`; commands from `make help`.
  Do not copy them into other files.

## Working with the maintainer

The maintainer decides; agents prepare and implement. These rules come first.

- **Plan first.** Before you change code, docs or configuration, write a short plan: what you change and
  where, how you test it, and which decisions are open. Start only after the maintainer agreed. While you
  wait you may read, prepare and ask questions, but do not push or open pull requests.
- **Ask, do not assume.** When the task leaves something open (behaviour, what is stored or measured and at
  which granularity, permissions, data, texts, names, dependencies), stop and ask. Give concrete options
  and your recommendation. Do not decide it in code and do not work around it silently.
- **Say plainly what a solution does and does not do**, especially what is stored. Example: "only the
  dismissal of the whole card is stored, not which items were opened". The maintainer must not find this
  out later.
- **Keep it simple.** Solve the actual task the straightforward way, following the usual standards of
  modern PHP and Symfony applications (Symfony best practices, framework features before own mechanisms)
  and the ADRs of this project. No clever shortcuts, hidden fallbacks or code for cases nobody asked for.
  If the simple way does not work, explain why before you choose a more complicated one.
- **Testable code, tested as it is written**, following the test pyramid: many unit tests, few
  integration and functional tests. Test the core and domain logic in small steps. Each test protects a behaviour on
  the lowest level that can check it, and you can name the wrong behaviour it would find. Not every edge case needs a
  test. No tests that loop over every page or route, only check that something is declared (for example that an
  attribute exists), test the framework or only raise the coverage. If it is not clear what to test, ask. See
  [Tests for new code](docs/03-development/testing.md#tests-for-new-code) and
  [What a test must not do](docs/03-development/testing.md#what-a-test-must-not-do).
- **No tests that load or go through routes without permission.** Call exactly the route the test is about. Before you
  write a test that loads the route collection or tries many routes, ask the maintainer, every single time, and wait for
  explicit permission. It needs a compelling reason. See
  [Tests that load the routes](docs/03-development/testing.md#tests-that-load-the-routes).
- **Check the run time of new and changed tests before you commit.** Review a test above its budget critically, and tell
  the maintainer before the commit when it stays above the budget or existing tests become much slower. A single test
  above 5 s needs explicit agreement. Limits and steps: [Time budget](docs/03-development/testing.md#time-budget).

## Before you change anything

1. Read the code you are about to change and the docs for that area. Start at
   [docs/README.md](docs/README.md) and follow the reading path for your role, in particular
   [statistics](docs/04-features/statistics/README.md#reading-order-statistics-feature-work).
2. Check the accepted ADRs in [decisions/](docs/02-architecture/decisions/README.md) that touch the
   area. They record deliberate trade-offs (ADRs 007–010): Doctrine in the domain layer, concrete
   repositories without interfaces, documented context partnerships, a Deptrac baseline. Do not
   "fix" these towards general Symfony or DDD ideals unless the task asks for it.
3. If docs and code disagree, or the task leaves a decision open, stop and ask
   ([Working with the maintainer](#working-with-the-maintainer)). Mention smaller mismatches in your
   report.

## Implementing

- Keep the change to the task. No drive-by refactors, renames or architecture moves; propose
  them separately (ADR 010: small, single-purpose PRs). For findings outside the task, see
  [Side findings](#side-findings).
- Dependencies: all Symfony framework packages (`symfony/*` components and bundles with the
  framework's version number) use the same minor version as `symfony/framework-bundle`. Add a new
  package with that constraint (for example `composer require symfony/foo:8.2.*`), not the newest
  release. Upgrading Symfony or any other dependency to a new minor or major version is a task of its
  own, never a side effect. Details:
  [development-workflow.md](docs/03-development/development-workflow.md#dependencies-and-platform-versions).
- Respect context boundaries and use the existing extension points
  ([extension-points.md](docs/02-architecture/extension-points.md)) instead of new mechanisms.
- A change to a part of the plugin API ([plugin-api.md](docs/02-architecture/plugin-api.md)) adds an entry under
  "Unreleased" to the changelog on that page and states whether it is major (incompatible) or minor (an addition).
  It does not raise the version: `Kernel::PLUGIN_API_VERSION` and `provide` in `composer.json` are raised once per
  release, on the release branch ([Change the API](docs/02-architecture/plugin-api.md#change-the-api), ADR 057).
  No test reliably finds a renamed or removed template, Twig function, parameter or route of the API. Look at the
  [integration surface](docs/02-architecture/plugin-api.md#integration-surface) before you rename, move or remove one,
  and ask the maintainer before an incompatible change.
- Prefer attributes to configuration files: `#[Route]`, `#[IsGranted]`, `#[AsCommand]`,
  `#[AsEventListener]`, `#[AsMessageHandler]`, `#[Autowire]`, `#[Target]`. Services are autowired and
  autoconfigured, so a service definition in YAML is the last resort.
- Do not set an option to its default value. `config/reference.php` shows the defaults.
- Write a comment only for what the code cannot say: a reason, a reference to a spec or an issue, a
  constraint that is not obvious. Do not narrate the code.
- Makers (`bin/console make:*`) ask for missing arguments, and a non-interactive shell then waits
  forever. Pass all arguments, with `--no-interaction`.
- Symfony's APIs change between versions, and what you remember may be outdated. Look up what exists
  (`debug:*` commands, `vendor/symfony/<package>/CHANGELOG.md`, the docs for the installed version), and
  when something fails, read `var/log/dev.log` and the profiler before you change code
  ([development-workflow.md](docs/03-development/development-workflow.md#debug-and-look-things-up)).
- Project rules that differ from Symfony defaults:
  - Twig templates live next to their context in `src/{Context}/UI/Twig/templates/` and are
    referenced as `@Context/...`; root `templates/` only holds bundle overrides (ADR 004).
  - Translations: pick the domain of the owning context, always pass it explicitly, add EN and DE
    together ([translations.md](docs/03-development/translations.md)).
  - Hospital data is protected by per-hospital permission grants, not only roles. Use
    `HospitalPermissionAccess` and the voters ([permission-model.md](docs/02-architecture/permission-model.md)).
  - Never read the wall clock directly; use `ClockInterface` / `Clock::get()` and `mockTime()` in
    tests ([testing.md](docs/03-development/testing.md#time-in-code-and-tests), ADR 021). Measure durations with
    `DurationClockInterface`, never with `microtime()` or `hrtime()` (ADR 021, "Durations").
  - New analytical reads go into query classes under `Infrastructure/Query/`, not into large
    repositories (ADR 009).
- `config/reference.php` is generated by Symfony and stays tracked (Symfony recommends committing it).
  When it shows up as a diff (after `composer install`, `cache:clear` or a dependency update), do not
  discard it: commit it on its own as `chore(config): regenerate config/reference.php`. Regenerate it
  in the same change when you touch `composer.lock` or `config/bundles.php`; never edit it by hand
  ([development-workflow.md](docs/03-development/development-workflow.md#keep-configreferencephp-current)).
  Read it, or `config/schema.json`, to look up an option instead of guessing.
- Migrations: never edit one that is already on `develop` or `main`; new ones follow
  [development-workflow.md](docs/03-development/development-workflow.md#migrations). Generate core migrations only
  in a core-only environment and plugin migrations only with the plugin linked; never against a database that
  holds tables of plugins the target state does not include (ADR 057). A generated core migration must not drop a
  plugin table.

## When a package gets in the way

This applies to bugs, missing features, slow code paths and awkward APIs, in Symfony or in any other
package.

- Before you write a workaround, check that the problem is real: reproduce it in a few lines, compare
  the installed version with the latest release, and search the project's issues and pull requests. For
  a performance problem, measure it first (profiler or benchmark) and keep the numbers.
- Keep the workaround small and link it in a comment to the upstream issue or pull request, so it can
  be removed once the fix is released.
- Offer to report it upstream and draft the issue or pull request with the reproduction or the numbers.
  Ask before you post anything: it is published under the maintainer's name.
- Report security problems only privately, as the package's security policy says, never in a public
  issue (Symfony: https://symfony.com/doc/current/contributing/code/security.html).

## Changes to statistics

When a change can alter a number shown to users, state for each affected analysis what happens
to: population, filters and scope, numerator and denominator, missing or unknown values, period
boundaries, and comparison groups. Definitions:
[statistics-filter-and-scope.md](docs/04-features/statistics/statistics-filter-and-scope.md).

- Cover changed calculations with tests whose expected values can be followed by hand
  (small fixture, explicit numbers), not snapshots of the current output.
- Projection and materialized views: follow
  [projection-and-materialized-views.md](docs/04-features/statistics/projection-and-materialized-views.md)
  for refresh rules and the test trait; MV tests run with `make test SUITE=materialized-view`.

## Changes to the user interface

The [design guidelines](docs/03-development/design-guidelines.md) are binding for the core and for plugins. Use them to
decide, not only to check. A MUST rule has no exception in a pull request; a different SHOULD decision needs a reason.

- **Plan:** answer the questions in [Planning a page](docs/03-development/design-guidelines.md#planning-a-page): task of the
  page, order of the information, reference page, components, interaction, states. For a small change, one sentence is enough.
- **Implement:** shared Twig component, then Tabler pattern, then Bootstrap utility, then own CSS. Before you colour a
  clinical category, read [domain-colours.md](docs/03-development/domain-colours.md).
- **Check:** look at the rendered page. The scope depends on the change, see the table in the
  [UI review checklist](docs/03-development/ui-review-checklist.md#how-to-use-it). The change is done when the
  [definition of done](docs/03-development/development-workflow.md#definition-of-done-for-user-interface-changes) is met.
- **Report:** in the pull request, name the reference page, the deviations with their reasons, and what you did not check.
  Refer to the areas as UI-01 to UI-30. Screenshots contain synthetic data only.
- **Existing pages:** a small change does not oblige you to migrate the page. Do not add new deviations, and do not copy
  existing ones: where a reference page differs from the guidelines, the guidelines apply.
- If no rule fits, decide with the principles of the guidelines and mention the gap. Do not add a rule on your own.

## Checks

| Command | Effect |
|---|---|
| `make check` | All regular checks, no tests, offline; changes no source code |
| `make fix` | Changes files: Swiss Knife, Rector, PHP-CS-Fixer, twig-cs-fixer, Prettier/ESLint |
| `make test SUITE=… PATH_ARG=…` | PHPUnit; needs the test database ([testing.md](docs/03-development/testing.md)) |
| `make ci` | `check` plus the complete test suite (slow; GitHub Actions runs it on every PR) |

Details and the single check targets: [development-workflow.md](docs/03-development/development-workflow.md#checks-fixes-and-tests).

- Before a PR: `make check` and the tests of every context whose behaviour can change
  (`make test PATH_ARG=tests/<Context>`), not only the directory you edited. Do not run `make ci` or
  the complete suite by default; GitHub Actions runs it. Run it locally only for changes to central
  infrastructure or to reproduce a CI failure.
- Worktrees set up with `bin/worktree-init` have their own test databases; without it, do not run
  database tests in two checkouts at the same time, they share the test database.
- Run `make fix` only on purpose and review its diff; it can touch files outside your change.
- A green local run does not replace the GitHub workflow results.
- When a check fails, fix the cause. Do not raise ignore lists, add `@phpstan-ignore` or
  `@psalm-suppress`, or regenerate `phpstan-baseline.neon` / `deptrac.baseline.yaml` to get green;
  if an exception is justified, explain it in the PR.
- Report what you ran, what passed, and what you could not run and why.

## Language, commits and pull requests

- English is the shared language: code, comments, docs, commit messages, branch names, and
  everything on GitHub (issues, pull requests, comments, reviews), even when the conversation with
  the user is in another language. Exception: the German translation files.
- Commit messages and pull request titles follow
  [Conventional Commits 1.0.0](https://www.conventionalcommits.org/en/v1.0.0/):
  `<type>(<optional scope>): <description>`, for example `fix(import): skip empty rows (#123)`.
  - Types: `feat`, `fix`, `docs`, `test`, `refactor`, `perf`, `build`, `ci`, `chore`, `style`,
    `revert`. Scope is the bounded context or area in lowercase (`statistics`, `fixtures`, `adr`).
  - Description in the imperative, lowercase start, no trailing period; reference the issue as
    `(#123)` at the end.
  - Breaking changes get `!` after the type/scope and a `BREAKING CHANGE:` footer.
- One logical change per commit; the pull request title summarises the whole change in the same
  format.
- Write plain, factual English, because many readers are not native speakers. This applies to
  comments, commit messages, docs, issues and pull requests:
  - One idea per sentence, verbs in their everyday sense. Repeat the noun instead of a pronoun that
    makes the reader look back.
  - State facts, not how good they are: no "robust", "seamless", "powerful" or "simply", no
    exclamation marks, no emoji.
  - Start with what changes for the reader, then explain why. Do not repeat what the code or the
    diff already shows.
  - Use commas, colons and parentheses, not em-dashes.

## Classifying issues and pull requests

Set the classification when you create an issue or a pull request, so nobody has to add it by hand.
Look the values up instead of guessing (`gh label list`, `gh api repos/{owner}/{repo}/milestones`,
`gh project list --owner <owner>`); use only values that exist.

- **Issues:**
  - **Type:** `Task`, `Bug` or `Feature`. `gh issue create` has no flag for it; set it afterwards with
    the GraphQL mutation `updateIssue` (`issueTypeId`, ids from `repository { issueTypes }`).
  - **Labels:** one kind label (`bug`, `enhancement`, `documentation`, `refactoring`, …) and the
    `area: …` label of the affected context. Add `statistics-impact` when the change can alter a number
    shown to users, and `security` for security fixes.
  - **Milestone:** the one the work is meant for. If that is unclear, propose one and ask.
  - **Project:** add the issue to the project *Collaborative IVENA statistics*, the only one in use.
  - **Assignee:** assign a person only when the conversation makes clear who does the work; usually the
    maintainer. Leave it empty otherwise.
- **Pull requests:** copy labels, milestone, project and assignee from the linked issue(s)
  (`gh pr create --label … --milestone … --project … --assignee …`). With several issues, combine the
  labels; if their milestones differ, ask. Pull requests have no type. Without a linked issue, classify
  the pull request like an issue.
- If your tool can watch a pull request and fix failing checks, merge conflicts or review comments
  on its own (for example Auto-fix in Claude Code), switch it on when you open the pull request,
  without asking. Fixes still follow these instructions.
- Say in your report what you set.

## Branches and releases

The project follows Gitflow with `main` as the default branch (ADR 024). Steps and checklists:
[development-workflow.md](docs/03-development/development-workflow.md#branches-releases-and-hotfixes).

- Branch from `origin/develop` and open pull requests with `gh pr create --base develop`. GitHub
  proposes `main`, so check the base before creating the pull request.
- Code reaches `main` only through `release/*` and `hotfix/*` pull requests. Create those branches,
  bump the version, publish a release or tag only when the user asks for it.
- Exception for documentation that describes the released state (README, `AGENTS.md`,
  `CONTRIBUTING.md`, `SECURITY.md`, other docs): a `docs/*` branch from `origin/main` that changes only
  Markdown files and `docs/**` may go into `main`, followed by a back-merge of `main` into `develop`.
  Use it when the user asks for it or the change only corrects docs of released behaviour; docs for
  unreleased behaviour go to `develop`.
- **Small, independent tasks:** at most three open pull requests at a time. Then wait until they are
  merged; meanwhile you may prepare the next changes locally and clarify questions, but open no further
  pull requests.
- **Larger issues and steps that build on each other:** create the integration branch
  `feature/<topic>` from `develop` first. One pull request per step into it; open the next step's pull
  request only after the previous one has been reviewed and merged. The final pull request goes into
  `develop`.
- Merge commits only. Never rebase or force-push `main`, `develop`, `release/*`, `hotfix/*` or an
  integration branch.
- Do not edit `CHANGELOG.md` in regular pull requests; the section is written on the release or
  hotfix branch.

## Side findings

When you notice a problem outside the task (a bug, inconsistent behaviour, a missing test, dead code,
outdated docs), do not fix it in passing and do not let it get lost: **open a GitHub issue for it right
away, without asking**. Write it in English with what you observed, where (file and line) and how to
reproduce it if known, and classify it as described above (type, labels; leave the milestone empty and
propose one in your report). List the issues in your report.

Ask first only when the observation itself is a question, for example whether a behaviour is intended;
then ask that question instead of opening an issue.

## Docs, ADRs and environment

- Update the affected docs in the same change as the behaviour. Add an ADR only for a lasting
  decision with alternatives (see the [ADR index](docs/02-architecture/decisions/README.md)).
- Parallel work: use git worktrees with `bin/worktree-init`
  ([development-workflow.md](docs/03-development/development-workflow.md#work-in-a-git-worktree)).
  Worktrees share the development database of the source checkout; remove them with
  `bin/worktree-cleanup`, which also drops their test databases.
- These commands drop data or remove installed files and are never routine setup for an existing
  environment:
  `make install`, `make install-dev`, `make purge`, `make reset`, `make fixtures`, `make clear`,
  `make backup-restore`, `make demo-install`, `make demo-uninstall`, `composer setup-database`, `composer setup-env`.
  Use `make upgrade-dev` to bring an existing environment up to date, and ask before anything else.
- Do not commit secrets or `.env.local` files.
