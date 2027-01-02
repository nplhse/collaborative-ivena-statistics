# Testing

## Test types

- **Unit / integration / functional** via PHPUnit under `tests/`
- **Fixture and generator tests** under `tests/DataFixtures/` (reference YAML, pattern validation, synthetic data generator), split into `Unit/`, `Integration/` and `Functional/` like every context
- **Import integration tests** for CSV processing, reject behaviour, and upload validation (Excel / unsupported extensions)
- **Command tests** for requeue and exit-code behavior
- **JavaScript tests** with Node's built-in runner: `npm run test:js`, also part of `make lint-js`. They cover the encounter data preparation tool (`tests/Encounter/DataPrep/*.test.js` with the test bundle, see [data-preparation-tool.md](../04-features/encounter/data-preparation-tool.md#tests)), admin scripts (`tests/Admin/JS/*.test.js`) and the sidebar search filter (`tests/Shared/JavaScript/*.test.js`). A new directory has to be added to the `test:js`, `lint` and `format` scripts in `package.json`.

## Test levels and conventions

The suite is a pyramid: many simple unit tests, focused integration tests that prove components work together, and few functional tests that go through the web interface from end to end. Functional tests are the slowest and most expensive to keep, so a behaviour that can be checked lower down is checked there (#1348).

### Which level for what

Pick the lowest level that can test the behaviour, in this order:

1. **Unit test** with real value objects and entities, and stubs or fakes for collaborators.
2. **Unit test with an in-memory fake** for persistence, where application logic sits around simple persistence (see [Fakes and the database](#fakes-and-the-database)).
3. **Integration test with the database**, only for what needs it: queries and their SQL semantics, materialized views and the projection, migrations, transactions and locking, Doctrine mapping. Mocks and spies for the parts that are not under test are fine.
4. **Functional test** (HTTP or console) for the entry points and main flows: page wiring, access rules, redirects and the assumptions between layers. Functional tests do not re-check every calculated value, label or translation; that belongs to the levels below.

| What | Level |
|---|---|
| Calculations, mappers, presenters, policies, validators | Unit, with the data passed in instead of a repository |
| Application services with logic around simple find/save/delete | Unit with an in-memory fake and a contract test |
| Query classes, repository read methods, MVs, projection, non-trivial SQL | Integration against PostgreSQL with a small, hand-checkable fixture |
| Controllers, commands, access rules, main flows | Functional, one test per behaviour, not per value |

Each behaviour is tested on one level. When a calculation is covered at query or service level, the HTTP test only checks that the page shows it. Tests under `tests/*/Unit/` boot no kernel and touch no database; a test that needs either belongs under `Integration/`.

### Tests for new code

- Write the tests together with the code, in the same pull request, mostly as unit tests (see the pyramid
  above).
- Fix a bug by writing a test that reproduces it first, and check that it fails without the fix.
- Test what matters for the domain: the rules, calculations and decisions of the change, in small steps and mostly as
  unit tests, with expected values that follow from the input by hand. Not every edge case needs a test. Test an edge
  case when a wrong result there would matter, for example a wrong number or data shown to the wrong person.
- Before you write a test, name the wrong behaviour it would find. If you cannot name one, leave the test out.
- Agents ask the maintainer when it is not clear what to test, or whether a test is worth its cost.
- Do not add tests that only execute code to raise the coverage, that
  mock everything, or that snapshot the current output.
- Check the coverage of the changed code locally before you open the pull request:
  `make coverage PATH_ARG=tests/<Context>/…` (needs PCOV or Xdebug) or `COVERAGE=1` with
  `make test-unit`. Do not push again and again to let the CI find missing tests or coverage gaps.
- If something is hard to test, take it as a design signal and simplify the code rather than building
  test scaffolding around it.

### What a test must not do

The audit in #2817 found the same patterns in many slow tests. Before you add a functional or database test, name
what it protects, and leave it out when the answer is only "the code runs".

- **No loops over every key, page, route, view or role over HTTP** when they run through one code path. Test one
  representative case over HTTP and the rest where the rule lives, for example in the query or the policy. Access
  rules are the exception: each entry point keeps its own access test.
- **No tests that load, search or loop over the routes of the application** without the maintainer's permission, see
  [Tests that load the routes](#tests-that-load-the-routes).
- **No tests that only check that something is declared.** An attribute, a tag or a registration that exists says nothing
  about whether it is right. Example: a test that looks for `#[IsGranted]` on every controller passes with the wrong
  role. An access test signs in a user and checks who gets in and who does not.
- **No safety net for what others are responsible for.** Each context and each plugin tests its own behaviour. No
  central test checks that all of them did.
- **No tests of the framework.** EasyAdmin's standard filters, paging, sort links and hidden columns, Symfony's
  method and CSRF handling, "the bundle is enabled", "the service is registered" and "every name in a list exists"
  are tested upstream or fail on their own.
- **No rules in controllers or queries that only HTTP or the database can reach.** Move the rule into a small class
  or service, test it as a unit, and keep one functional test for the wiring.
- **No second test of the same behaviour on a higher level.** If a docblock says "tested in FooTest", the class does
  not assert it again.
- **No tests for the coverage number.** Reflection on private methods, tests that pass whatever the code does and
  tests for one-line getters are not written. A red `codecov/patch` check alone is no reason to add a test.
- **No fixture per test or per data-provider case** when several tests read the same data: load it once per class
  (see [Fast database tests](#fast-database-tests)).

### Tests that load the routes

A test calls exactly the route it is about. It does not load the route collection of the application or of a plugin,
and it does not go through many routes to check something about them. Such tests have repeatedly caused very long run
times and rarely protected anything of value.

This covers every way to do it, for example `getRouteCollection()`, the service `routing.loader`, `debug:router`, a data
provider with many routes, or a command or service that loads the routes itself. A small `RouteCollection` that a unit
test builds itself is fine.

An exception needs a compelling reason why the behaviour can only be checked this way. **Agents ask the maintainer
before they write such a test, every single time,** and name the reason, the alternatives and the expected run time.
They write it only after explicit permission. Permission for one test does not cover the next one, and an existing test
of this kind is no precedent.

### Structure

- **Unit test paths mirror `src`**: `src/Statistics/ClosureAnalytics/Application/Volume/ClosureVolumeClock.php` is tested in `tests/Statistics/Unit/ClosureAnalytics/Application/Volume/ClosureVolumeClockTest.php`, with the namespace to match. A test named after a behaviour rather than a class (`ClosureVolumeWindowEdgesTest`) sits next to the main class it exercises.
- **One behaviour per test**, readable without knowing the whole fixture set. Few helpers, no logic (loops, conditions) in the test itself; repeat cases go into a `#[DataProvider]`.
- **Arrange, Act, Assert**: three blocks separated by blank lines, one act per test. Comments only where the blocks are not obvious.
- **Expected values can be followed by hand**: small fixtures with explicit numbers, not snapshots of the current output (see [AGENTS.md](../../AGENTS.md#changes-to-statistics) for statistics).
- **Standards first**: PHPUnit and Symfony test tooling as documented (`TestCase`, `KernelTestCase`, `WebTestCase`, PHPUnit attributes), `zenstruck/foundry` factories for entities and `zenstruck/browser` for HTTP flows where it makes the test clearer. No project-specific test frameworks beyond thin base classes such as `DatabaseKernelTestCase`.
- **Current PHPUnit API.** Rector's PHPUnit set for the installed version (`withComposerBased(phpunit: true)` in `rector.php`) replaces deprecated calls, so `make rector-check` flags them in new tests too. Examples on PHPUnit 13: `expectExceptionMessageIsOrContains()` instead of `expectExceptionMessage()`, and a test that only proves that nothing is thrown carries `#[DoesNotPerformAssertions]` instead of calling `expectNotToPerformAssertions()` or `addToAssertionCount()` (#2465).
- **No deprecations.** A test run fails on every deprecation that our code causes: `failOnDeprecation` is on, `DOCTRINE_DEPRECATIONS=trigger` makes Doctrine report its deprecations, and deprecations that a library triggers because our code calls it are not hidden (#1746). Fix the cause in the same change. A deprecation that only a library causes, for example after an update, is fixed with that update or gets an issue with a link to the upstream report. A `<deprecationFilter>` in `phpunit.dist.xml` is no way out: ParaTest 7.31, which `bin/run-tests` uses, does not apply PHPUnit's deprecation filters.
- **The regular test kernel.** A test that needs another kernel (another environment, bundles left out) makes CI compile an extra container. Avoid it; where it is needed, register the kernel in `bin/warmup-test-kernels` (see [CI reference](#ci-reference)).
- **Encounter tests use the test bundle, not the ED visit plugin** (#2714, #2731). The core tests under `tests/` run
  against the schemas of the test bundle `InpatientStayTestBundle` (`tests/Fixtures/Plugin/InpatientStay/`):
  `test_visit` creates encounters and contributes a schema module to the data preparation tool, `inpatient_stay`
  attaches records to them, and `probe` tests the import seam.
  The helpers in `tests/Support/Encounter/` write these records: `TestVisitFileBuilder` builds files,
  `EncounterDataFixtures::insertTestVisit()` inserts a visit with its encounter, and
  `EncounterAllocationFixtures::assignAllocation()` assigns an allocation through the core contract. Tests of the ED
  visit plugin and its helpers (`EdVisitFileBuilder`, `EdVisitDataFixtures`, `MatchingDataFixtures` and others) live
  in the [repository of the plugin](https://github.com/nplhse/cois-ed-visit). `PluginBoundaryTest` keeps it that way: no file under `tests/` names a class, a table
  or a path of the plugin (`testTheCoreTestsUseNoCodeOrTableOfTheEdVisitPlugin`,
  `testTheCoreTestFilesNameNoPathOfTheEdVisitPlugin`). `NoEncounterSchemaTest` and
  `AllocationAndClosureImportWithoutSchemaTest` cover the application without any encounter schema
  (`KernelWithoutEncounterSchemas`).
- **The test bundle uses every public hook of the plugin API** (ADR 057, #2891). A new hook gets a small class in
  `InpatientStayTestBundle` first, and a test under `tests/Plugin/Integration/TestBundle/` checks that the core
  reaches it. Entries that users would see answer only for the role `ROLE_INPATIENT_STAY_TEST`, which no account has,
  so other tests see no change. `MinimalPluginTestBundle` (`tests/Fixtures/Plugin/MinimalPlugin/`) is a plugin with
  nothing but `PluginBundleInterface`. `HospitalNotesTestBundle` (`tests/Fixtures/Plugin/HospitalNotes/`) is a plugin
  without encounter schema that stores hospital and personal data, with a hospital data removal participant and an
  account removal participant (#2894).
- **No dependence on the debug kernel.** The database job runs with `APP_DEBUG=0`, so a test must pass without debug: `debug:config` and other container debug commands compile the container again, and the profiler's `db` collector works only because `when@test` enables Doctrine profiling.

### Time budget

Guide values per test method, measured locally as described below:

| Level | Budget |
|---|---|
| Unit | well under 100 ms |
| Integration | under 1 s |
| Functional | under 2 s |

Acceptance tests have their own budget, see [Acceptance tests](#acceptance-tests-user-stories).

Whoever adds or changes tests checks their run time **before the commit**:

1. Run the new and changed test classes alone, and once together with the other tests of their directory in one process. Some tests become slow only after others (#3103).
2. Review a test above its budget critically. Is it needed? Does it check the behaviour on the lowest level that can show it? Is the setup too expensive (kernel, container, fixtures, routes)? A slow test can also point at slow application code: profile it before deciding whether the test or the code has to change.
3. Agents tell the maintainer before the commit when
   - a new or changed test is still above its budget after the review, or
   - an existing test class becomes at least 50 % and at least 1 s slower.

   The message names the test, the measured time, the cause and the options.
4. A single test above 5 s counts as a defect in the test, its setup or the application. It is committed only with the maintainer's explicit agreement.

The pull request names the measured time of every test above its budget. CI does not check these limits, because its times vary too much.

### How to measure

CI runners vary by ±20–25 % in every job, and a single test by up to a factor of four, so single CI runs say little.

- **Per change:** run the touched test classes locally, serially, before and after, with `XDEBUG_MODE=off APP_DEBUG=0` (after `APP_DEBUG=0 bin/console cache:clear --env=test`).
- **For the suite:** use the CI time only as the median over at least five runs on `develop`, together with the test count of the day.
- Find slow tests with `php bin/report-slowest-tests 25` after a run, or from the JUnit file of a CI run. Profile a single test with `XDEBUG_MODE=profile`.
- Xdebug in `develop` mode skews timings. Use Xdebug 3.4.7 or newer: older versions break Doctrine's lazy ghosts (see [CI reference](#ci-reference)).

## Run locally

```bash
make test                              # full suite
make test SUITE=unit                   # unit layer only
make test SUITE=functional             # functional layer only
make test PATH_ARG=tests/Statistics    # single bounded context
make test ARGS="--filter FooTest"      # passthrough to PHPUnit
make testdox SUITE=unit
make coverage SUITE=integration       # clover + HTML report in var/coverage/report + summary
make test-unit                         # unit suite via ParaTest, as the CI unit job
make test-database                     # all other suites via ParaTest, as the CI database job
```

`make test` runs PHPUnit serially and stops at the first failure. `make test-unit` and `make test-database` run the same groups as the two CI jobs in parallel (`PROCESSES=4` by default) and do not stop early. `COVERAGE=1` writes the clover report to `var/coverage/logs/clover-unit.xml` / `clover-integration.xml` (needs PCOV or Xdebug), `JUNIT=1` writes `junit-unit.xml` / `junit-integration.xml`. Each ParaTest worker uses its own test database (`dbname_suffix` with `TEST_TOKEN`), and each git worktree its own set of them (`TEST_DATABASE_SUFFIX`, see [Work in a git worktree](development-workflow.md#work-in-a-git-worktree)).

Files work the same way: the test environment keeps media, data extract exports, the maintenance flag, import files (with their rejects and pending uploads), backups, the reference catalog and the geodata (hospital isochrones, prepared locations) under `var/cache/test`, one directory per ParaTest worker (`when@test` in `config/services.yaml`), never in the development storage under `var/` (#2228, #1889). `BACKUP_DIR` does not apply in tests. A test that stores an import file builds the path with `App\Tests\Support\Import\TestImportStorage` instead of writing `var/imports/…`; `ImportFileStorage` only resolves paths below `app.imports_base_dir`.

After a test run, slowest tests from the PHPUnit duration cache:

```bash
php bin/report-slowest-tests 10
```

## Test suites

PHPUnit suites are defined in `phpunit.dist.xml`: `all`, `unit`, `integration`, `functional`, `system`, `acceptance`.

Cross-cutting group: `materialized-view` (tests that refresh or install the overview materialized views; tag them with `#[Group('materialized-view')]`, see [projection-and-materialized-views.md](../04-features/statistics/projection-and-materialized-views.md#refresh-after-test-fixtures)).

There is no browser group: tests with `zenstruck/browser` use Symfony's kernel browser and run in the regular suites; no test needs a real web server or JavaScript (#2064).

When adding a new bounded context under `tests/`, register its `Unit` / `Integration` / `Functional` directories in the matching named suites in `phpunit.dist.xml`. The CI unit job only runs the `unit` suite.

`make check-phpunit-suite-dirs` (part of `make lint` and the Linting workflow) fails if a layer directory that contains `*Test.php` files is missing from its named suite, or if a suite lists a directory that does not exist.

## Acceptance tests (user stories)

The top of the pyramid (#1783). Each main workflow of the app is told as a user story and proven by **one** test
that goes through the app from end to end, as the user would. Everything the story passes on the way is tested in
detail on lower levels. These tests do not replace the functional tests for access rules, error cases and page
wiring.

- **Place and suite:** `tests/Acceptance/<Area>/<Story>StoryTest.php`, suite `acceptance` (run in the database job
  of CI; locally `make test SUITE=acceptance`), group `acceptance`. Base class `AcceptanceTestCase`.
- **Form:** the story is the docblock of the class, in the first person of the user. One test method, with
  `zenstruck/browser`: forms are filled and buttons clicked by their labels, and the user follows links from mails
  (`linkInMail()`). Mail is sent in the request of the form, so the test intercepts the redirect before it reads the
  mail. Imports run synchronously in the test environment; other queued messages are handled by the test itself.
- **Data:** one small, explicit fixture per story (factories, a few CSV rows), never the full fixture set.
  Encounter data comes from the test plugin `InpatientStayTestBundle`, never from the ED visit plugin or real data.
- **No JavaScript.** The browser is Symfony's kernel browser. Parts that run in the browser, such as the data
  preparation tool, have their own JavaScript tests; a story starts from what such a part produces. Where a page
  needs a script to send a form (a hidden field filled by a search, a Turbo frame, the analysis context of the
  statistics), the test sends the same request the script would and says so in a comment.
- **Time budget:** up to 5 s per story, because it goes through a whole workflow.
- **Functional tests a story covers** end to end are removed, unless they check more than the story does.

| Area | Story | Test |
|---|---|---|
| Account | A visitor registers, confirms the address from the mail and signs in | `Account/RegisterAndSignInStoryTest` |
| Account | A user resets a forgotten password from the mail and signs in with the new one | `Account/ResetForgottenPasswordStoryTest` |
| Account | A user switches on the sign-in link and signs in with a link from the mail | `Account/SignInWithLoginLinkStoryTest` |
| Account | A user sets up two-factor authentication and signs in with a code | `Account/SignInWithTwoFactorStoryTest` |
| Hospital | A participant asks for a hospital, an administrator approves, the hospital shows under My Hospitals | `Hospital/ClaimHospitalStoryTest` |
| Hospital | An owner gives a colleague access, the colleague sees the hospital, the owner removes the access again | `Hospital/ShareHospitalAccessStoryTest` |
| Data | An owner uploads allocations, sees the rejected row and finds the rest in Explore and the statistics | `Data/UploadAllocationsStoryTest` |
| Data | An owner uploads a closure list and sees it in the closure analytics | `Data/UploadClosuresStoryTest` |
| Data | An owner deletes an import and its allocations disappear from Explore and the statistics | `Data/DeleteImportStoryTest` |
| Data | An owner uploads inpatient stays of the test plugin and finds them in Explore | `Data/UploadEncounterDataStoryTest` |
| Use | An owner narrows the statistics to the own hospital and a quarter, opens the explorer and downloads its CSV | `Use/ExploreStatisticsStoryTest` |
| Use | An owner exports the allocations of a quarter with the export tool | `Use/ExportOwnAllocationsStoryTest` |
| Use | A researcher requests a data extract, the Board approves, an administrator releases it, the researcher downloads it | `Use/RequestDataExtractStoryTest` |
| Other | A user sends feedback, an administrator reads it in the feedback inbox | `Other/SendFeedbackStoryTest` |
| Other | An administrator makes a newly registered user a participant with the link from the mail | `Other/MakeParticipantStoryTest` |


## Test doubles

Prefer the lightest double that matches what the test asserts. PHPUnit’s `createMock()` can act as stub, spy, or mock depending on usage — choose the API that communicates intent.

| Need | Prefer | PHPUnit |
|------|--------|---------|
| Unused constructor dependency | Dummy | `createStub()` (no method setup) or a null object |
| Control collaborator **input**; assert SUT output | Stub | `createStub()` + `method()->willReturn(…)` |
| Verify a **side effect** after the act | Spy | `createStub()` + `willReturnCallback` recording into an array, then `assert*` (since PHPUnit 12 a `createMock()` without `expects()` raises a "No expectations were configured" notice) |
| Exact call count / `never()` is the spec | Mock | `createMock()` + `expects(…)` |
| Stateful collaborator across several calls | Fake | Hand-written class under `tests/*/Doubles/` (see Import) |

Heuristics:

- Asserting on a return value or domain state → stubs for queries; real value objects / entities (do not mock them).
- Asserting that mail / messages / writes happened → spy before a strict mock.
- Seal a mock (`->seal()` on its last configured method, PHPUnit 13) only when "no other call may happen" is what the test is about, for example a store or client whose extra write or request would be a bug. Then every method that was not configured fails when called. Do not seal loggers, URL generators or the DBAL `Connection`: an incidental extra call would break the test without a bug behind it. Existing tests are not converted (#2639).
- Persistence → a fake behind an interface we own, or an integration test with Foundry; see below.

Do not introduce Mockery or Prophecy for application tests.

### Fakes and the database

ADR [009](../02-architecture/decisions/009-ports-repositories-query-objects-and-naming.md#amendment-november-2026-1348-testing-persistence) sets the rules:

- **Repositories and query classes are tested against PostgreSQL.** Mocking them leaves the SQL untested, and an in-memory database is no substitute (materialized views, PostgreSQL-specific SQL).
- **Never mock what we do not own**: no doubles of `EntityManagerInterface`, `Connection` or other Doctrine types.
- **A fake pays off for simple access** (find, save, delete) used by application logic. It sits behind a narrow interface in the owning context's `Application/Contract/`, lives under `tests/<Context>/Doubles/`, and a **contract test** proves that the fake and the Doctrine implementation behave the same: one trait with the expectations (`tests/<Context>/Contract/`), used by a `TestCase` for the fake (unit) and by a `KernelTestCase` for the real implementation (integration). The contract is a trait and not a base class so the unit test stays a plain `TestCase`: a `KernelTestCase` in the unit suite boots the kernel through the Foundry extension (#2230), which `UnitTestsBootNoKernelTest` refuses. A contract whose implementations all run without a kernel may stay an abstract `TestCase` (`RowReaderContract`).
- Complex queries are not faked; they would have to be implemented twice. The code that uses them gets the query result as data, or stays an integration test.

Reference: the import ports in `src/Import/Application/Contracts/` (`RowReaderInterface`, `RejectWriterInterface`) with the fakes in `tests/Import/Doubles/` and `AllocationImporterTest`. Their contract tests are `tests/Import/Contract/RowReaderContract.php` (fake and `SplCsvRowReader`) and `tests/Import/Contract/RejectWriterContract.php` (fake, `SplCsvRejectWriter` and `DoctrineRejectWriter`).

PR checklist: see [CONTRIBUTING.md](../../CONTRIBUTING.md) — stub by default, spy for side effects.

## Fast database tests

Database tests make up most of the CI time. Keep them fast without weakening what they assert (#833).

- **Factory defaults are lazy.** In a Foundry factory's `defaults()`, wrap every relation that queries or creates rows (`::random()`, `::randomOrCreate()`, `::createOne()`) in `LazyValue::new(fn () => …)`. It then only runs when the test does not pass that value. A random condition that decides about the relation goes inside the closure too: `LazyValue::new(fn (): ?object => self::faker()->boolean(20) ? FooFactory::randomOrCreate() : null)`.
- **Many objects: one flush.** When a test creates dozens of objects in a loop or with `createMany()`, wrap it in `Zenstruck\Foundry\Persistence\flush_after(function () { … })`. Without it, every object is flushed on its own. Example: `ClosureVolumeIncrementalRebuildTest`.
- **Config read at compile time** forces extra container builds in tests. Prefer `%env()%` values that are read at runtime (example: the CSP `report-uri`, so `bin/check-prod-csp` builds one prod container for both cases).
- **Property info is cached per process.** The debug test kernel has no property info cache, so Live Components would parse the same docblocks on every render. `config/packages/property_info.yaml` (`when@test`) adds an in-memory cache that lives as long as the PHP process ([`ProcessPropertyInfoCache`](../../tests/Support/PropertyInfo/ProcessPropertyInfoCache.php)); it never outlives a run, so changed docblocks are always read fresh.
- **Hashes at the lowest cost.** `when@test` lowers the cost of the password hashers (`security.yaml`) and of the 2FA backup codes (`app.two_factor.backup_code_hash_cost`). A test that builds a hash itself uses `password_hash($value, PASSWORD_BCRYPT, ['cost' => 4])`; at the default cost every hash and every check takes about 0.25 s (#1348).
- **Sign in without the login form** unless the sign-in is what the test is about: `loginUser()` or Browser's `actingAs()`. The form adds the cookie decision and four requests to every test. Where a test needs the form, `CookieConsentTestHelper` stores the cookie decision directly instead of posting the banner. `loginUser()` records no password, so actions that need a recent sign-in ([re-authentication](../04-features/user/authentication.md#re-authentication)) send it to the login page; use `PasswordLogin::loginUser()` (`tests/Support/Security/`) for them, with a time more than two hours ago to test the re-authentication.
- **Rate limits: use the limit up beforehand.** `DeniesRateLimiter` replaces a limiter with an exhausted one, so a test needs one request instead of a loop up to the limit. The replacement lives in the kernel, so the client needs `disableReboot()` when it sends more than one request. Keep one real sequence where it proves how the limiter is wired.
- **Rate limiter state persists.** In `test` the `cache.rate_limiter` pool is stored on the filesystem, so limiter state survives from one test (and one run) to the next; `when@test` in `rate_limiter.yaml` relaxes most limiters. A test that exhausts one of the others in a real sequence clears the pool itself (`$client->getContainer()->get('cache.rate_limiter')->clear()`). Do not clear it in a shared `setUp()`: that boots an extra kernel per test (#1940).
- **Load data that several tests start from once per class.** A class with `#[ShareSetUpBeforeClassChanges]` (DAMA) keeps what `setUpBeforeClass()` writes for all its tests; each test still rolls back its own changes, to a savepoint after `setUpBeforeClass()`. Only use it for data the tests do not have to see in a fresh database, such as a fixture group (`loadFixtureGroupsForTheClass()` in `LoadsFixtureGroups`) or rows made with Foundry factories (`createDataForTheClass()` in `CreatesDataForTheClass`). Keep the ids in static properties and load the entities again in each test. A test that needs other data loads it itself; the purge and the rows are rolled back after it (#1348). A test whose own data would mix with the shared rows goes into a class of its own (#2201).

To find slow tests, run the suite and then `php bin/report-slowest-tests 25`, or read the JUnit file of a CI run. Profile a single test with `XDEBUG_MODE=profile` before changing it; the cause is not always the data setup.

## Tests with two database sessions

DAMA runs every test inside one uncommitted transaction, so a second connection sees none of its
fixtures. A test that needs real concurrency (for example two imports inserting the same encounter)
commits a minimal fixture through its own plain DBAL connection with raw SQL (no audit rows), removes
it in `tearDown()`, and sends the competing statement asynchronously with the `pgsql` extension
(`pg_send_query_params`), which CI installs. Example: `ConcurrentEncounterInsertTest` in the ED visit plugin, with the helpers in `tests/Support/Encounter/TwoSessionEncounterFixtures.php` and the plugin's `EdVisitTwoSessionFixtures`; the core `EncounterCleanupHospitalLockTest` uses the same helpers with the test schema `test_visit`; it waits for the blocked session by polling `pg_stat_activity`, not with a fixed sleep. Each ParaTest
worker has its own database, so the committed rows never reach another worker.

## Background messages in tests

In the test environment the transports `async_priority_high`, `async_priority_low` and `async_mail` are in-memory transports with `serialize=true` (`when@test` in `config/packages/messenger.yaml`). Every message is serialized as on the Doctrine transport, so a message that cannot be serialized fails in the test too. The `failed` transport stays on Doctrine, and the messages that `when@test` routes to `sync` are still handled at once.

`KernelTestCase` and `WebTestCase` include Symfony's `MessengerAssertionsTrait`:

- `getQueuedMessages('async_priority_low')` and `assertQueuedMessageCount(1, 'async_priority_low', WarmBenchmarkingCache::class)` check what was queued.
- `consumeQueuedMessages('async_priority_low')` handles the queued messages through a real worker and returns how many it handled. Middleware and worker listeners run as in production, so `messenger_metric` rows and the `job_run` rows of registered jobs are written, and retries play out at once without their delay. The failure that ends the retries is thrown in the test.

Examples: `BenchmarkingCacheWarmingTest`, `CaseFlowCacheWarmingTest` and `ClosureVolumeBurdenWarmingTest` in `tests/Statistics/Functional/Controller/`. A test of one handler may still call the handler directly. The kernel empties the in-memory transports before each request of the test client; the trait still sees the messages queued during the earlier requests, until the kernel is shut down. A message dispatched in a database transaction that is rolled back stays queued in memory, while the Doctrine transport would roll it back with the transaction (#2682).

## Time in code and tests

Application code never reads the wall clock directly (ADR [021](../02-architecture/decisions/021-wall-clock-access.md)). Otherwise `mockTime()` cannot control it and tests depend on the real date.

| Where | Use |
|-------|-----|
| Services | Inject `Psr\Clock\ClockInterface`, call `$this->clock->now()` |
| Entities, value objects, static helpers | `Symfony\Component\Clock\Clock::get()->now()` |
| Twig templates | `clock_now()`, e.g. `clock_now()|date('Y')`, instead of `'now'|date` |
| Tests | `use ClockSensitiveTrait;` and `self::mockTime('2026-05-15 10:00:00')` |
| Durations (run times, "finished in …s", telemetry) | Inject `App\Shared\Application\DateTime\DurationClockInterface`: `$started = $this->durations->start();`, later `$this->durations->elapsedMilliseconds($started)` (also `elapsedNanoseconds()`, `elapsedSeconds()`); never `microtime()` or `hrtime()` |

Absolute values stay fine: `new \DateTimeImmutable('2026-05-01 00:00:00')`, `new \DateTimeImmutable('@'.$timestamp)`, `new \DateTimeImmutable($row['created_at'])`. Relative values go through the clock: `$this->clock->now()->modify('first day of this month')` instead of `new \DateTimeImmutable('first day of this month')`, `$this->clock->now()->getTimestamp()` instead of `time()`, `$this->clock->now()->format('Y')` instead of `date('Y')`.

Parsing with `createFromFormat()` always starts the format with `!`: `\DateTimeImmutable::createFromFormat('!Y-m-d', $value)`. Without it, every field the format does not mention comes from the current time, so `'Y-m-d'` returns the date with the time of day the code runs at.

Input strings need the same care, because PHPStan only sees constant strings (#2181). A date from a console option, a query parameter, a cursor or a form either accepts only absolute values with a strict format (`createFromFormat('!Y-m-d', $value)`, then compare `format()` with the input), or reads relative values from the clock: `new DatePoint($value, reference: $this->clock->now())` (`Symfony\Component\Clock\DatePoint`). `new \DateTimeImmutable($input)` would turn "-2 days" or "today" into the wall-clock date. Values the application stored itself (database columns, manifests) are absolute and stay fine; a cursor or link parameter comes back through the request and counts as input.

Console input is declared as a string and parsed that way too, never as a typed `#[Option]` or `#[Argument]` of type `\DateTime*` (also not in a `#[MapInput]` class). Symfony resolves typed dates against the clock only inside the framework's `Application`; a command run without it, as in every `CommandTester` test, reads "yesterday" from the system time and ignores `mockTime()` (#2191).

Durations follow the clock in tests (#1755, ADR 021 "Durations"). With `mockTime()` every duration is 0 until the test lets time pass with `$clock->sleep(2)`; then it is exact, so a test can expect `runTime === 2000` or "finished in 2.00s". A test that does not care about durations does nothing. Without `mockTime()` durations are real. A unit test passes `new App\Tests\Support\DateTime\ClockDurationClock($mockClock)` for `DurationClockInterface`. Production measures with the monotonic `hrtime()` (`HrtimeDurationClock`, the only place that reads it).

PHPStan checks PHP only; in templates `'now'|date` reads the system time unnoticed.

PHPStan reports violations in `src/` with the identifiers `wallClock.dateTime`, `wallClock.function`, `wallClock.createFromFormat`, `wallClock.consoleDateInput` and `wallClock.duration` (`microtime()` / `hrtime()` outside `HrtimeDurationClock`); there is no baseline for them. A deliberate exception needs `@phpstan-ignore wallClock.function (reason)`.

## Static analysis and linting

```bash
make check     # every check, no tests, changes no code
make analyse   # PHPStan and Psalm only
```

Both analysers stay (#2465). PHPStan (level 6) also covers `tests/`, `bin/` and `config/` and carries the project
rules; Psalm adds the taint analysis and finds unused code. Since Psalm 7, `make psalm` runs the taint analysis too, so
`make check` reports a tainted flow before the Security Scan does.

- **Unused code:** `psalm.xml` sets `markAllNonInternalCodeAsApi`. Every public class and member counts as an entry
  point, because Psalm sees neither the Twig templates nor the services the container calls
  ([#2622](https://github.com/nplhse/collaborative-ivena-statistics/issues/2622)). Psalm reports unused private
  methods, properties and variables, but no unused public class or method. Do not add `@psalm-suppress` for unused
  public code; it has no effect. Remove unused private code instead of suppressing the finding, unless something
  Psalm cannot see uses it (a Doctrine-mapped column read with SQL); then suppress it on the property with the reason.
- **Suppressions:** suppress one issue type at the place it occurs and give the reason in the same line
  (`@psalm-suppress PropertyNotSetInConstructor Hydrated by Twig Component attributes.`). Put the docblock before the
  attributes; Psalm ignores a docblock between an attribute and the property.
  `psalm.xml` sets `findUnusedPsalmSuppress`, so Psalm reports a suppression that has no effect; remove it.
- **Taint findings:** fix them at the cause. Validate or escape the value, or mark a function that really sanitises it
  with `@psalm-taint-escape <kind>`. Where the flow is intended (the SQL an administrator writes for a data request)
  or Psalm cannot see why it is safe, put `@psalm-suppress TaintedInput` with the reason on the statement with the
  sink. Psalm reports a taint finding at the sink, so suppressing a single `Tainted*` type there has no effect.

Overview of checks, fixes and tests: [development-workflow.md](development-workflow.md#checks-fixes-and-tests).

## Translations (i18n)

Extract and lint (see [translations.md](translations.md) and [../06-reference/glossary-i18n-de.md](../06-reference/glossary-i18n-de.md)):

```bash
make trans-all      # extract EN for all app domains
make trans-de-all   # scaffold missing DE units
make trans-de       # scaffold missing DE units (messages only)
make lint-trans     # lint EN + DE catalogues
make lint-trans-de  # lint DE catalogue only
```

## Testing tools: adopted and rejected features

Reviewed for the upgrade to PHPUnit 13 and Psalm 7 (#2465), with Foundry 2.17 and Zenstruck Browser 1.15 installed. New tests use what is adopted; what is rejected stays out unless a new reason comes up.

**Adopted**

- Rector's PHPUnit set for the installed version and `#[DoesNotPerformAssertions]`, see [Structure](#structure).
- The new array assertions of PHPUnit 13 (for example `assertArraysAreIdenticalIgnoringOrder()`, `assertArraysHaveIdenticalValues()`) in new tests where they say more than `assertSame()` with a sorted array. Existing tests are not converted.
- Sealed mock objects, only where an extra call would be a bug, see [Test doubles](#test-doubles). Existing tests are not converted, because sealing makes them assert more than before (#2639).
- `withParameterSetsInOrder()` for a mock that must see given arguments in a given order. No test needs it today.
- One Dependabot group for PHPUnit, ParaTest and `sebastian/diff`, so they move together.

**Left to their own issues**

- Foundry's `memoize()` and the `auto` reset mode belong to the shared data setup (#2201).

**Rejected**

- `#[Retry]` and `--retry`: a retried test hides a flaky test instead of fixing it. Flaky tests get an issue.
- `zenstruck/mailer-test`: the Symfony mailer assertions (`assertEmailCount()` and the others) cover what the tests check.
- `zenstruck/messenger-test`: Symfony's `MessengerAssertionsTrait` on in-memory transports covers what the tests check (#2456), see [Background messages in tests](#background-messages-in-tests).
- The HTML and API browsers of Zenstruck Browser 1.16: functional tests use the kernel browser only.

**Suite duration.** The upgrade did not change the CI time measurably. The database job of the Testsuite workflow on `develop` took 7.6 to 11.7 min (median 9.8 min, 8 runs) on PHPUnit 12 and 10.0 to 12.4 min (median 10.4 min, 4 runs) on PHPUnit 13, inside the usual spread of the GitHub runners. The unit job stayed at about 1 min. PHPUnit 13 ships php-code-coverage 14, which counts executable lines differently: the project coverage moved from 96.43 % to 96.53 % without new tests.

## Relevant configuration

- PHPUnit: `phpunit.dist.xml`
- Test bootstrap: `tests/bootstrap.php`
- PHPStan: `phpstan.dist.neon`, project rules in `tests/PHPStan/Rules/`

## Code coverage

Coverage measures `src/`, including `src/Admin` with its EasyAdmin CRUD controllers (#1100). The only exclusion is `src/DataFixtures`: fixture loaders are run by `make fixtures`, not by PHPUnit, so they would only add uncovered lines. It is excluded in two places, `phpunit.dist.xml` (`<source><exclude>`) and `codecov.yml` (`ignore`); keep both in sync when the list changes.

**Unit tests must not load classes they do not run** (#2230). For a source file that a run never loads, php-code-coverage takes the executable lines from its static analysis; for a loaded file it keeps only the lines PCOV reports. The two differ for heredocs, arrow functions and `match` arms. Codecov merges the unit and the integration clover, so a line only the static analysis counts becomes a missed line, and a unit test that loads many classes as a side effect (for example by loading a bundle's `services.php`) makes the project coverage change between runs. Such tests belong in the integration suite, which runs those classes anyway (`cois-ed-visit/tests/Integration/EdVisitBundleServicesTest.php`).

## CI reference

- **Unit job** (parallel, no database, PCOV): `make test-unit COVERAGE=1 JUNIT=1`, clover artifact `coverage-unit`
- **Database job** (parallel, PostgreSQL, PCOV): `make test-database COVERAGE=1 JUNIT=1`, suites `integration,functional,system,acceptance`, clover artifact `coverage-integration`. The list lives in `DATABASE_SUITES` in the `Makefile`; use it, not `all` with `--exclude-testsuite unit`: `all` contains the unit folders too, so they would run twice.
- **Extra test containers are compiled before the tests** (#1343). Some tests boot another kernel than the regular test kernel: `KernelWithoutEncounterSchemas` (#1300), the kernel of the test installation in `tests/Fixtures/Installation/` (ADR 061) and the demo kernel (`DemoEnvironmentConfigTest`). Compiling such a container inside a test took one to two and a half minutes under PCOV and blocked a ParaTest worker. `make test-database` therefore runs `make test-warmup` first (`bin/warmup-test-kernels`, without PCOV). The test cache itself is warmed without PCOV too. A new test kernel class belongs in `bin/warmup-test-kernels`.
- **The prod kernel without a database** (#1684, #1685): `bin/check-prod-without-database` points `DATABASE_URL` at a closed port and handles `GET /health` (expects its 503 JSON with `database: unreachable`) and `GET /` with and without the consent cookie (expects the HTML error page with 503), each with its own kernel. It runs in the same job; locally: `APP_ENV=prod APP_DEBUG=0 php bin/check-prod-without-database`.
- **The prod CSP header is checked outside the test suite** (#1343): `bin/check-prod-csp` runs in the **Prod kernel smoke** job, which builds the prod container anyway, and handles `GET /data-prep/latest.json` with `SENTRY_DSN` empty and set (#974). That job has no database, so the script uses this stateless route, which needs none and answers 200; only the header is checked. Locally: `APP_ENV=prod APP_DEBUG=0 php bin/check-prod-csp`.
- **The database job runs without the debug kernel** (`APP_DEBUG=0`, #1343). Debug kernels collect query backtraces, trace every event and check container freshness on each boot; without them the DB tests need about 40 % less time and memory. What stays the same:
  - Doctrine profiling is switched on explicitly in `when@test` (`profiling: true`), because the query-count tests read the profiler's `db` collector and Doctrine would otherwise tie it to `kernel.debug`.
  - Container deprecations are checked by `make lint-container` in the Linters workflow (`--no-debug`); runtime deprecations (`trigger_deprecation()`) reach PHPUnit with or without debug. The tests never enabled the `DebugClassLoader`.
  - A non-debug container is not rebuilt when a file changes. CI builds it fresh. Locally, `make test*` keeps the debug kernel; to run like CI, clear the cache first: `APP_DEBUG=0 bin/console cache:clear --env=test`, then `APP_DEBUG=0 make test-database`.
  - Locally, use Xdebug 3.4.7 or newer (#1840). Before that version, Xdebug in any mode but `off` breaks the PHP 8.4 lazy ghosts Doctrine loads entities as: when an exception is thrown while a ghost is an argument on the stack, the initialised entity later reads as empty through `(array) $entity`, which is how Doctrine reads field values ([Xdebug #2375](https://bugs.xdebug.org/view.php?id=2375), [#2359](https://bugs.xdebug.org/view.php?id=2359)). Depending on test order this shows up as an `UPDATE` that sets every column to `NULL`, or as entities without an identifier, so EasyAdmin edit forms reject associations ("The selected choice is invalid"). Check with `php -v`; CI does not load Xdebug.
- **Coverage job** (after both succeed): one Codecov upload with both clovers, no flags (full project coverage)
- **Prod kernel smoke**: `composer install --no-dev` (with Composer scripts, so `cache:clear` boots the prod kernel), `lint:container`, `asset-map:compile`, `bin/check-prod-csp` and `bin/check-prod-without-database` in `APP_ENV=prod`
- **Installations from the project template** ([ADR 061](../02-architecture/decisions/061-application-installations-and-plugins.md)): the workflow `.github/workflows/installation.yml` runs `bin/check-installation` for a production installation without development packages and for a demo with the preset `single`.
  - The script follows the README of [cois-project](https://github.com/nplhse/cois-project): create the project, set it up, open pages with their assets, then add the plugin [cois-ed-visit](https://github.com/nplhse/cois-ed-visit) and open pages again. The demo also signs in and looks for allocations and ED visits.
  - It uses the commit under test and the `main` branches of the template and the plugin, not released packages.
  - It compares the files with the template. An unexpected file usually means that Symfony Flex applied a recipe for a new package of the application. Add the entry of this package from `symfony.lock` of the application to `symfony.lock` of the template.
  - The check is not required for a merge. An installation has no `composer.lock` at the start and gets the newest allowed versions, so a release of another project can break the check.
  - Locally: commit first, start an empty PostgreSQL server of its own, and pass checkouts of the template and the plugin: `DATABASE_PORT=55432 bin/check-installation demo ../cois-project ../cois-ed-visit /tmp/check`. The script deletes nothing, so the folder and the databases `installation_check` and `installation_check_demo` stay.
- CI writes only the clover report; the HTML and text reports come from `make coverage`
- CI runs ParaTest without `--stop-on-failure`, so a red run lists every failing test. Test results reach Codecov for red runs too.
- The test jobs install Composer dependencies with `--no-scripts` (the `cache:clear` auto-script would build an unused dev container)
- Either test job failing fails the workflow; the coverage job does not run unless both succeed
- **Coverage runs on every PR**, including step PRs into integration branches, so coverage stays high at every step and is not only checked on `main`. PCOV makes the tests about 2.4× slower; this cost is accepted, and speed-ups come from the tests and workflows instead (decided in #833)
- A new push to a PR cancels the previous run. A pull request that only changes `docs/**` or Markdown files still starts the workflows, but the changes job (`.github/workflows/changes.yml`) skips the code jobs; skipped jobs count as passed for the checks the rulesets require (#1183). Pushes to `main` and `develop` with only such changes start no workflow
- Workflows: `.github/workflows/tests.yml`
- Codecov: [`codecov.yml`](../../codecov.yml)
- Linting: `.github/workflows/lint.yml`
- Security scan: `.github/workflows/security.yml` — Psalm taint analysis (`vendor/bin/psalm --taint-analysis`, same version and `psalm.xml` as `make psalm`, which runs the same analysis in the Linting workflow since Psalm 7), results go to GitHub code scanning as SARIF
- Dependency audit: the job `dependency-audit` in the same workflow runs `make audit-composer` and `make audit-importmap` for `main` and `develop` every Sunday at 03:17 UTC, before the weekly Dependabot pull requests, and on a manual run (`workflow_dispatch`). It fails on a known advisory in `composer.lock` or `importmap.php` and only reports abandoned packages (#2542). Scheduled runs use the workflow file of `main` for both branches, so the job installs the PHP version from `config.platform.php` of the checked-out branch (#3400).
- `importmap:audit` asks the GitHub advisory API. It sends the token in `GITHUB_TOKEN` when the variable is set (`config/packages/http_client.yaml`); without a token, GitHub allows 60 requests per hour and IP. The job `dependency-audit` passes the workflow token, so it does not depend on the rate limit for unauthenticated requests (#3400). This job is the only place that runs `importmap:audit`; the Linting workflow runs only `make audit-composer` on pull requests (#2629). A package with a known advisory pinned in `importmap.php` therefore shows up in the next Sunday run, not in the pull request.
- Importmap updates: the job `importmap-outdated` in the same workflow and at the same time runs `importmap:outdated` on `develop` and creates, updates or closes the issue "Outdated importmap packages" (`.github/scripts/report-outdated-importmap.sh`, #1749). It is the only job with `issues: write`.
- Next versions: `.github/workflows/next-versions.yml` runs the unit and database tests on the next PHP version every Sunday at 04:30 UTC (on `develop`) and on a manual run (on the branch it is started on). It is informative only and never runs on pull requests; its job summary lists the packages that do not declare support for that version yet ([ADR 053](../02-architecture/decisions/053-platform-support-policy.md)). Like every scheduled workflow, it only runs on schedule once it is on `main`.
- Pushes to `main` and `develop` run Linting, Testsuite and Security Scan; the weekly security scan runs on the default branch (`main`)

## Rector and EasyAdmin CRUD lifecycle hooks

EasyAdmin 5 declares `persistEntity()`, `updateEntity()`, and `deleteEntity()` with `object $entityInstance` in `AbstractCrudController`. CRUD controller overrides must use the same parameter type — not an entity-specific type (PHP forbids narrowing `object` to e.g. `Post`).

After an EasyAdmin upgrade, run `composer install` so `vendor/` matches `composer.lock`. If Rector behaves unexpectedly locally, clear `var/cache/rector` and `var/cache/rector-phpstan` (Rector's internal PHPStan cache, kept per checkout so a removed worktree cannot break other checkouts, #1132) and re-run `vendor/bin/rector --dry-run`. CI restores the Rector cache from earlier runs; a change to `composer.lock` or `rector.php` starts with a fresh one.

## Common pitfalls

- Tests using `#[ResetDatabase]` or `DatabaseKernelTestCase` belong under `tests/*/Integration/` (or higher layers), not `tests/*/Unit/`: the CI unit job runs ParaTest without PostgreSQL. The same goes for tests that boot the kernel (`KernelTestCase`).
- Missing test database or wrong `DATABASE_URL`
- `terminating connection due to administrator command` in a filtered run: the first `#[ResetDatabase]` reset terminates DAMA's kept connections; `MaterializedViewAwareOrmResetter` drops them afterwards ([details](../04-features/statistics/projection-and-materialized-views.md#test-only-reset-decorator), #887). If it shows up again after a DAMA upgrade, check `DamaStaticConnections`.
- Materialized views not refreshed in statistics-related tests
- Missing `fixtures.scale` in test env (see `config/packages/test/fixtures.yaml`)
- Queue expectations in tests vs `when@test` routing (sync)

## Related documentation

- Statistics projection: [../04-features/statistics/projection-and-materialized-views.md](../04-features/statistics/projection-and-materialized-views.md)
- Fixtures: [fixtures.md](fixtures.md)
- Development: [development-workflow.md](development-workflow.md)
