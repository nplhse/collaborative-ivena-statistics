# ADR 021: Read the current time only through the Symfony clock

**Status:** accepted

## Context

Issue #694 was a test whose result depended on the current date. Fixing it (#702) and moving the statistics request path to the Symfony clock (#703) showed many places that read the wall clock directly: `new \DateTimeImmutable()`, `new \DateTimeImmutable('now')`, `'today'`, `'first day of this month'`, `time()`, `date('Y')`.

`ClockSensitiveTrait::mockTime()` cannot see these calls. A request in which only some code follows the mocked clock works with two different "now" values. Tests then pass or fail depending on the real date and cannot simulate a month change, a new year or a future date. A review of #703 found one more such place after the PR was opened, so checking by hand is not enough (issue #705).

## Decision

### Application code reads the time from the clock

- Services inject `Psr\Clock\ClockInterface` and call `$this->clock->now()`.
- Entities, value objects and static helpers, which cannot receive services, call `Symfony\Component\Clock\Clock::get()->now()`. This is the same global clock that backs the `clock` service and that `mockTime()` replaces.
- Write timestamps in entities (`createdAt`, `updatedAt`, `reviewedAt`, …) follow the same rule. Wall-clock timestamps also make tests depend on the date (sorting, "last 30 days" filters), and the fix is mechanical.
- Tests may keep using `time()` and `new \DateTimeImmutable()`; the rule only covers `src/`.

### PHPStan enforces it

Four project rules in `tests/PHPStan/Rules/` are registered in `phpstan.dist.neon`:

| Identifier | Reports |
|------------|---------|
| `wallClock.dateTime` | `new \DateTimeImmutable` / `new \DateTime` and `date_create()` / `date_create_immutable()` without a value or with a relative constant string |
| `wallClock.function` | `time()`, `date()` / `gmdate()` / `idate()` / `getdate()` / `localtime()` without a timestamp, `mktime()` / `gmmktime()` without a year, `strtotime()` with a relative constant string and no base timestamp |
| `wallClock.createFromFormat` | `createFromFormat()` on `DateTimeImmutable`, `DateTime` and their subclasses, `date_create_from_format()` and `date_create_immutable_from_format()` with a constant format that neither starts with `!` nor ends with `|` |
| `wallClock.consoleDateInput` | console `#[Option]` / `#[Argument]` parameters and properties (also in `#[MapInput]` classes) typed as `\DateTimeInterface` or a class implementing it: outside the framework `Application` Symfony resolves them from the system time (#2191) |
| `wallClock.duration` | `microtime()` and `hrtime()` anywhere except in `HrtimeDurationClock` (durations, see the amendment of December 2026 below; #1755) |

- A string is **absolute** when it starts with `@` (Unix timestamp) or `date_parse()` finds year, month and day in it (`'2026-05-01'`, `'2026-05-01 +1 day'`, `'2026-05'`). Everything else (`'now'`, `'today'`, `'midnight'`, `'10:00'`, `'Monday'`, `'-30 days'`, an empty string) is relative and reported.
- Only constant strings are checked. Expressions such as `$row['created_at']` or `$date.' 00:00:00'` almost always carry an absolute value from the database or the request; reporting them would cause many false positives.
- `microtime()` and `hrtime()` were allowed at first because they measure durations; since #1755 they are reported too (`wallClock.duration`, see the amendment of December 2026 below). `->modify('-1 day')` stays allowed: it is relative to a given value.
- Each error names the fix (`ClockInterface`, `Clock::get()->now()`). A deliberate exception needs `@phpstan-ignore wallClock.function (reason)`.
- `createFromFormat()` fills every field the format does not mention from the wall clock: `createFromFormat('Y-m-d', '2026-03-01')` returns the current time of day. Formats therefore always start with `!`, which resets those fields (`'!Y-m-d'` is always midnight). `|` at the end does the same and is accepted, but the code uses `!` throughout. Formats that are not constant are not checked (#821).

### Existing code is baselined

Occurrences that existed when the rule was introduced were listed in `phpstan-baseline-wall-clock.neon`, separate from `phpstan-baseline.neon`, so new code was checked immediately. The baseline was reduced module by module, Statistics first (#801). It is empty and has been removed together with its include; every occurrence in `src/` is now reported.

## Consequences

- PHPStan fails on a new wall-clock read in `src/`, so the problem is caught in CI instead of in review or months later in a failing build.
- Code that switches to the clock gets `DatePoint` from `now()`. It extends `DateTimeImmutable`, so Doctrine `datetime_immutable` columns and type declarations keep working.
- Without `mockTime()` the clock returns the real time, so behaviour does not change; it only becomes controllable in tests.
- The rules live in `tests/` (autoload-dev) and are covered by `RuleTestCase` tests in `tests/PHPStan/Unit/`. Their fixtures in `tests/PHPStan/Unit/Rules/data/` are excluded from PHPStan, Rector and PHP-CS-Fixer.

## Amendment (December 2026, #1755): durations

The decision above left `microtime()` and `hrtime()` allowed because they measure durations. That let a runtime limit
of the public id backfill read `microtime()` unnoticed, so its tests had to wait 2.2 s on the real clock (#1389,
PR #1753). About 50 duration measurements in `src/` read the two functions directly: run times stored with an import
or a storage measurement, "finished in …s" in commands, job run traces and telemetry.

### Decision

- Durations are measured through one service, `App\Shared\Application\DateTime\DurationClockInterface`.
  `start()` returns a start mark (an `int`); `elapsedNanoseconds()`, `elapsedMilliseconds()` (rounded) and
  `elapsedSeconds()` take that mark and return the time since then. The service keeps no state, so measurements may
  overlap and nest (a job run around an import around one row).
- In production `HrtimeDurationClock` reads `hrtime()`. It is the only place in application code that reads a
  clock for durations. `hrtime()` is monotonic: unlike `microtime()` it does not jump when the system clock is set, so
  a duration is never negative or skewed.
- In the test environment `App\Tests\Support\DateTime\ClockDurationClock` replaces it and derives durations from the
  clock. `mockTime()` therefore decides durations as well: without `sleep()` every duration is 0, after
  `$clock->sleep(2)` it is exactly 2 s. Tests without `mockTime()` measure real time. Unit tests pass
  `new ClockDurationClock($mockClock)`.
- `NoWallClockFunctionCallRule` reports `microtime()` and `hrtime()` in `src/` and `plugins/*/src` with the
  identifier `wallClock.duration`, except in `HrtimeDurationClock`. The call sites moved one bounded context at a
  time (Shared and Storage, Import, Encounter, Statistics) before the rule was switched on; there is no baseline.

### Alternatives

| Alternative | Why not |
|---|---|
| Report `microtime()` only and keep `hrtime()` allowed | A limit measured with `hrtime()` would again go unnoticed (the case of #1389), and durations would stay uncontrollable in tests. |
| Report both, with an allow-list of telemetry and pacing classes | The list grows with every new telemetry class and is an ignore list in effect. |
| Keep the rule unchanged and only document | The case of #1389 can happen again. |
| `symfony/stopwatch` | Only a development dependency here; measures with `microtime()` itself (not monotonic, and invisible to PHPStan in `vendor/`); not controllable through `mockTime()` (only through the PHPUnit bridge's per-namespace `ClockMock`); a profiler tool with more than needed. |
| A duration object per measurement (`start(): Duration`) | An object per measured row in the import telemetry; the start mark gives the same central unit conversion without it. |

### Consequences

- Code that measures a duration injects `DurationClockInterface`; a value object or static helper that cannot receive
  services gets the duration passed in.
- Tests can assert durations exactly (`runTime`, "finished in 2.00s") with `mockTime()` and `sleep()`.
- With `mockTime()` and no `sleep()`, measured durations are 0. Code must not divide by a measured duration without a
  guard; the call sites checked for #1755 only store, log, sum or print them.
