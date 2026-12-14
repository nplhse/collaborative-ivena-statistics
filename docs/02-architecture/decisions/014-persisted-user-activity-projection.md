# ADR 014: Persisted user activity projection

**Status:** accepted

## Context

The public user profile showed an activity feed that was rebuilt on every request from import, content and user data (milestones by rank, posts, comments, join date). This scales badly, mixes the read model with the source data and cannot represent hospital assignments (grants, owner changes) historically.

The project already has application events as plain classes, dispatched with `EventDispatcherInterface` after a successful flush: no domain event infrastructure, no outbox, no event sourcing. Messenger stays reserved for jobs (import, projection rebuild, mail).

## Decision

A persisted read-side projection `user_activity` in the User context:

- Append-only entity with a unique `deduplicationKey` and the feed index `(user_id, occurred_at DESC, id DESC)`
- Write API: the cross-context port `UserActivityRecorderInterface` (ADR 009). Producing contexts dispatch their own application events; their subscribers call the port. No new dependency User → Import/Content arises.
- Live events synchronously **after** commit/flush, like `UserRegistered`. `UserRegistered` is the only JOINED trigger (also after a user is created in EasyAdmin).
- A one-time idempotent backfill (`app:user-activity:backfill`, dry run by default, writes only with `--apply`). Historical owner changes come from the import chronology (importer segments), not from the audit log.
- The profile reads only `user_activity` (keyset pagination, JOINED last). Sidebar figures stay on count ports.

Activity is **not** a source of truth for assignments or import counts.

> **Note (v0.4-beta):** the backfill has run on every supported installation; `app:user-activity:backfill` was removed with the console command audit (#953). The deduplication keys it used remain the keys of the live events.

## Consequences

**Positive:**

- The profile feed is a simple keyset query
- Live events and the backfill share the same deduplication keys (no duplicates)
- Context boundaries stay intact through ports

**Negative:**

- The feed can lag behind the source data when a dispatch point is missing
- The owner history from the backfill is a heuristic (a change of importer ≠ formal ownership)
- Deleted grants cannot be reconstructed historically; dead links to deleted hospitals or posts remain in snapshots

## Alternatives

- **Keep rebuilding live** — rejected; expensive and incomplete for the hospital history
- **Event sourcing / outbox / a new queue only for activity** — rejected; out of proportion to the existing application event pattern
- **Doctrine lifecycle (`postPersist`/`postUpdate`) as a domain hook** — rejected; mixes persistence with meaning
- **Audit log as owner history** — rejected; the audit log stays separate and is not meant for the public feed

## References

- [001-projection-and-materialized-views.md](001-projection-and-materialized-views.md)
- [003-doctrine-messenger-transport.md](003-doctrine-messenger-transport.md)
- [007-bounded-contexts-and-dependency-directions.md](007-bounded-contexts-and-dependency-directions.md)
- [009-ports-repositories-query-objects-and-naming.md](009-ports-repositories-query-objects-and-naming.md)
