# Deptrac architecture checks

**Related:** [decisions/007-bounded-contexts-and-dependency-directions.md](decisions/007-bounded-contexts-and-dependency-directions.md), [decisions/008-shared-platform-and-domain-framework-coupling.md](decisions/008-shared-platform-and-domain-framework-coupling.md), [decisions/009-ports-repositories-query-objects-and-naming.md](decisions/009-ports-repositories-query-objects-and-naming.md), [decisions/010-architecture-guardrails-and-beta-scope.md](decisions/010-architecture-guardrails-and-beta-scope.md)

[Deptrac](https://github.com/deptrac/deptrac) enforces dependency rules between bounded contexts and layers. Configuration lives in [`deptrac.yaml`](../../deptrac.yaml) at the project root.

## Package

- **Package:** `deptrac/deptrac` (^4.6)
- **Not used:** `qossmic/deptrac`, `qossmic/deptrac-shim` (abandoned)

## Layer model

Each production bounded context has up to four layers:

| Layer | Path pattern |
|-------|----------------|
| `{Context}_Domain` | `src/{Context}/Domain/**` |
| `{Context}_Application` | `src/{Context}/Application/**` |
| `{Context}_Infrastructure` | `src/{Context}/Infrastructure/**` |
| `{Context}_UI` | `src/{Context}/UI/**` |

**Statistics** is one bounded context — all `src/Statistics/**` including submodules (ADR 009).

**Admin** has Application, Infrastructure, UI (no Domain). **Install** has Application and UI only.

Excluded from analysis: `DataFixtures`, Foundry factories, Faker providers, domain factories (same excludes as production routing in `config/routes/attributes.php`).

## Rules summary (target)

Aligned with ADR 007–009:

- **Intra-context:** UI may use Application/Domain; Application may use Domain; Infrastructure may use Domain/Application; Domain may use Shared layers and documented cross-context domain partnerships (e.g. `Allocation` ↔ `Import`, `User` ↔ `Hospital`)
- **Shared:** may depend on Shared layers and `User` only (ADR 008 exception); must not depend on feature contexts such as Feedback, Content, or Allocation
- **Admin:** may depend on all production context layers (CRUD back office)
- **No production context → Admin UI** (e.g. no imports of `Admin\UI\…Controller` for URL generation)
- **Documented partnerships:** Import/Allocation/Statistics/Engagement/Onboarding/User edges as defined in ADR 007
- **Encounter contract:** `Encounter_Contract` (`src/Encounter/Contract/`) is the public API for encounter schema plugins ([ADR 037](decisions/037-encounter-case-hub-and-schema-plugins.md)); every Encounter layer may use it, and it depends only on the plugin contract
- **Plugin context:** `Plugin_Contract` (`src/Plugin/Contract/`, the marker of plugin bundles) depends on nothing of the application; `Plugin_Application` (status model, [plugin components](extension-points.md#plugin-components)) only on it, `Plugin_Infrastructure` and `Plugin_UI` only on the plugin layers; `Encounter_Infrastructure` may use `Plugin_Application` to provide its encounter schemas ([ADR 057](decisions/057-plugins-as-separate-packages.md)); `Encounter_Infrastructure` may use `Statistics_Application` to answer `PluginAggregateAccessInterface` with its per-plugin grants ([ADR 059](decisions/059-plugin-contributions-to-statistics.md))
- **Plugins** (`Encounter_Plugin`: `plugins/*/src`, test bundles): the encounter and plugin contracts plus `Encounter_PluginApi` (named Encounter classes) and `Statistics_PageApiApplication` / `Statistics_PageApiUi` (the [Statistics page API](extension-points.md#statistics-pages)), the entity layers of other contexts and their extension points (#1300). The API layers take their classes out of the layer of their folder by a `bool` collector and keep that layer's rules, so the core's own rules do not change. `PluginBoundaryTest` is the exact list and fails CI

Pragmatic gaps (Doctrine `repositoryClass` on entities, Application → Infrastructure queries, UI → Infrastructure forms) are recorded in the baseline until refactors remove them.

## Baseline

Known existing violations are recorded in [`deptrac.baseline.yaml`](../../deptrac.baseline.yaml) (379 skipped violations as of Phase 3 introduction).

| Category | ADR | Examples |
|----------|-----|----------|
| Domain → own Infrastructure (`repositoryClass`) | 008 | Entity `repositoryClass` references |
| Application → Infrastructure (queries) | 009 | Application services using query classes |
| UI → Infrastructure (forms, DTOs) | Pragmatic gap | Form types referencing repositories |
| Shared → feature contexts | 007, 008 | Feedback mail types, Content navigation |
| Cross-context beyond strict matrix | 007 | `Content` → `Admin_UI`, `User` → `Admin` URL helpers |
| Layer direction within a context | Pragmatic gap | Application → UI in some Statistics paths |

**Do not** add skip rules for new violations without documenting the reason. When fixing a baseline entry, remove it from `deptrac.baseline.yaml`.

Entries added by hand carry the reason as a comment on the line, with the issue and the category from the table above,
for example `- App\…\HospitalRepository # #1102 UI uses own repository/query/voter (ADR 009)`. Regenerating the
baseline drops these comments, so add or remove single entries by hand instead.

Regenerate baseline after intentional architecture changes:

```bash
make deptrac-baseline
# or
composer architecture:baseline
```

Review the diff carefully before committing.

## Commands

```bash
make deptrac
# or
composer architecture:analyse
```

## CI

Since #1102 the lint workflow and `make check` run `make deptrac-strict`: a violation outside the baseline fails the build. Fix it in the code; if the dependency is intended, add it to a rule (a documented partnership, ADR 007) or to the baseline by hand with the reason (see [Baseline](#baseline)). `make deptrac` prints the same report without failing.

## References

- Issue [#258](https://github.com/nplhse/collaborative-ivena-statistics/issues/258)
- [bounded-contexts.md](bounded-contexts.md)
- [extension-points.md](extension-points.md)
