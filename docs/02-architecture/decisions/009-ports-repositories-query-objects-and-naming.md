# ADR 009: Ports, repositories, query objects, and naming

**Status:** accepted

## Context

The codebase uses concrete Doctrine `*Repository` classes extensively and has **no** repository interfaces. Cross-cutting extension points (import processors, report definitions, exporters) already use application contracts with tagged iterators. Analytical read paths have started to appear as dedicated query classes under `Infrastructure/Query/`, while large repositories such as `AllocationRepository` still accumulate many specialized read methods.

Statistics is one bounded context with internal submodules (`AnalysisExplorer`, `GenericAnalysis`, `Benchmarking`, …). Naming of DTO folders (`Dto` vs `DTO`) and contract folders (`Contract` vs `Contracts`) is inconsistent.

## Decision

### Repository interfaces

Do **not** introduce repository interfaces by default. Concrete Doctrine repositories are the standard persistence API inside a context.

Introduce interfaces / application contracts only when they provide clear value:

- Tagged extension points and registries
- Cross-context ports (e.g. projection rebuild)
- Swappable strategies (e.g. reject writers)

### Query objects for specialized reads

Keep repositories focused on aggregate persistence and simple lookups (find, save-related helpers, small scoped queries).

Specialized read paths—especially statistics, explore, dashboard, and reporting SQL—belong in dedicated query (or SQL builder) classes under the owning context’s `Infrastructure/Query/` (or an equivalent infrastructure query location already used by a submodule).

Rules of thumb:

- **New** analytical / multi-join / report-style queries should be added as query classes, not as additional public methods on a large repository
- Existing oversized repositories (notably `AllocationRepository`) are reduced **incrementally** on touchpoints or in dedicated complexity PRs—not as a single big-bang move before beta
- Query classes may use DBAL/ORM directly; they do not need a repository wrapper unless reuse inside the aggregate API is natural

### Statistics internal model

`Statistics` remains a **single** bounded context. Submodules are internal modules for organization and optional future Deptrac layers; they are not separate top-level contexts.

### Naming conventions (forward-looking)

For **new** code:

- Use `DTO` (uppercase) for DTO directories
- Use `Contract` (singular) for application contract directories

Bulk renames of existing `Dto` / `Contracts` trees are not required before beta; rename opportunistically when a file or folder is already being touched.

## Amendment (November 2026, #1348): testing persistence

"Clear value" for an interface now includes tests: an interface is also justified where it lets an in-memory fake replace database tests of application logic. Repository interfaces are still not introduced by default.

- **Repositories and query classes** are tested against PostgreSQL with small fixtures. They are not mocked and not replaced by an in-memory database: mocks leave the SQL untested, and the statistics depend on materialized views and PostgreSQL-specific SQL.
- **Calculations, mappers, presenters and policies** receive data instead of repositories and are unit-tested without doubles of persistence.
- **Application services with real logic around simple persistence** (find, save, delete; for example the import flow, feedback, approvals, notifications) may depend on a narrow interface in the owning context's `Application/Contract/`. Tests use a hand-written fake under `tests/<Context>/Doubles/`, and a contract test runs the same expectations against the fake and the Doctrine implementation.
- **Complex queries are not faked**; the fake would be a second implementation that needs its own tests.
- **Doctrine types are never mocked** (`EntityManagerInterface`, `Connection`, repositories we do not own).

The interface is added when a test needs it, not ahead of time, and only for the methods that test uses. How this looks in tests: [testing.md](../../03-development/testing.md#fakes-and-the-database).

Alternatives considered: keeping persistence tests on the database only (simple, but keeps application logic slow to test and pushes the suite towards database tests), and repository interfaces everywhere (rejected above). Sources: Symfony's guide on testing Doctrine repositories against a real database, and the "don't mock what you don't own" rule.

## Amendment (December 2026, #2569): reads from the application layer

Application services read through a repository or a query class in `Infrastructure/`, not through
`EntityManagerInterface::getRepository()`, `EntityManagerInterface::find()`, `ManagerRegistry::getRepository()` or a
DBAL `Connection`. Doctrine is allowed in the domain and application layers (ADR 007), but the SQL and the query
belong in the infrastructure layer.

- **Where Deptrac allows the dependency** (for example `Analytics_Application` and `Shared_Application` on their own
  infrastructure, or `Import_Application` on `Allocation_Infrastructure`), the service depends on the concrete
  repository or query class, without an interface ("no repository interfaces by default").
- **Where Deptrac forbids it** (most contexts on their own infrastructure), the read goes through a narrow interface
  in the owning context's `Application/Contract/`, with only the methods the service uses. A repository or a query
  class in `Infrastructure/` implements it and is wired with `#[AsAlias]`. Reading through the entity manager instead
  would be a dependency the layer rule forbids.
- **Examples:** `ContentIconUsageQueryInterface` and `ContentIconUsageQuery` for `app:content:check-icons` (#2569);
  `AnalyticsRetentionQuery`, used directly by `AnalyticsRawRetentionService` (#2748).
- **Existing reads** through `getRepository()`, `find()` or DBAL in application services are moved to these classes
  in #2748, one context at a time. This includes availability checks such as `SELECT 1` in the health check.
- **Loading the entity a service is about to change** counts as a read. A lookup such as
  `getRepository()->findOneBy()` or `EntityManagerInterface::find()` before a write goes through a contract like any
  other read.
- **Writes** (`persist`, `remove`, `flush`, `wrapInTransaction()`) stay allowed through `EntityManagerInterface` in
  application services. The entity manager is Doctrine's unit of work: it saves the changes of one use case together
  and keeps transactions across several entities simple. Hiding it behind write contracts would need one interface per
  entity and an own transaction abstraction, which contradicts "no repository interfaces by default" (#2748).
  Bulk writes through DBAL (`executeStatement()`, own transactions) stay allowed for the same reason: through the ORM
  they would be much slower.
- **Reads inside a transaction or row lock the service opened itself** may use that entity manager or connection
  directly. Example: the import run lifecycle reloads the locked import and run on the entity manager that holds the
  lock, and resets that manager after a failure. There the read is part of the write and of the application logic;
  a contract on another manager would read stale or closed state (#2748).
- **Checked by PHPStan:** `ApplicationReadRule` (`tests/PHPStan/Rules`) reports `getRepository()`, `find()` on the
  entity manager and reading methods of a DBAL connection in application namespaces. The allowed exceptions above are
  listed per file in `phpstan.dist.neon` with their reason; a new exception needs its own entry there (#2748).

This does not contradict "no repository interfaces by default": an interface exists only where the layer rule needs
it, and it describes what the application layer needs, not the whole repository.

## Consequences

**Positive:**

- Matches existing successful patterns (contracts for extension points, query objects for analytics)
- Gives a durable strategy to shrink repository hotspots without mandating interface noise
- Clarifies Statistics as one context for dependency rules

**Negative:**

- Boundary between “simple repository query” and “query object” still needs judgment
- More classes for read paths
- Naming debt remains until touchpoint cleanups

## Alternatives

- **Repository interfaces everywhere** — rejected; little test/isolation benefit given Doctrine-centric design
- **Keep growing repositories** — rejected; `AllocationRepository` size already harms changeability
- **Full CQRS framework / separate read DB** — rejected as operational and conceptual overhead for current scale
- **Write contracts for the application layer** (December 2026, #2748) — rejected; about 50 application services
  write through the entity manager, and an interface per entity plus a transaction abstraction would rebuild what
  Doctrine already does without a gain in isolation
- **Immediate global DTO/Contract rename** — rejected; noisy diff without behavioral gain

## References

- [../extension-points.md](../extension-points.md)
- [../bounded-contexts.md](../bounded-contexts.md)
- [001-projection-and-materialized-views.md](001-projection-and-materialized-views.md)
- [010-architecture-guardrails-and-beta-scope.md](010-architecture-guardrails-and-beta-scope.md)
- Issue [#258](https://github.com/nplhse/collaborative-ivena-statistics/issues/258)
