# ADR 056: Health status in Sentry

**Status:** accepted

## Context

`GET /health` is the target of the external uptime monitor (Sentry Uptime). It shows only `status`,
`checks.database` and `checks.storage`; the other checks (Messenger, scheduler jobs, media integrity, two-factor key,
research export, maintenance mode) only change the overall status. Two gaps followed from that (#2588):

- During a planned maintenance `/health` answered HTTP 200 `degraded` (ADR 046). Sentry Uptime only looks at the HTTP
  status, so a maintenance looked like normal operation.
- `degraded` never reached Sentry. A failed queue or an overdue job showed up only in the admin dashboard and in
  `app:check:health`.

Sentry Uptime passes a check on a 2xx answer and opens an issue after 3 failed checks in a row. Assertions on the
JSON body exist only in Sentry's early adopter program, and there are no maintenance windows; a monitor can only be
paused through the API with a token.

Options considered for the maintenance:

1. **`/health` answers 503 with the status `maintenance`** (chosen).
2. **Deployer pauses the uptime monitor through the API.** Needs the token on the deploying machine and misses a
   maintenance switched on by hand with `app:maintenance on`.
3. **A public `checks.maintenance` and a JSON assertion in Sentry.** Depends on an early adopter feature.

Options considered for `degraded`:

1. **A scheduled job reports changes of the checks as Sentry events** (chosen).
2. **Logs only.** Log alerts depend on the Sentry plan; issue alerts work on every plan.
3. **One Sentry cron monitor per check or job.** The Developer plan allows very few monitors (#974).

## Decision

1. **A maintenance is an outage with its own status.** While the maintenance mode is on, `/health` answers HTTP 503
   with `"status": "maintenance"` and `Retry-After: 300`, like the pages users get. The uptime monitor opens an
   issue only when the maintenance lasts longer than its failure tolerance (3 minutes with a check every minute),
   and the response shows that it is a maintenance. `app:maintenance on` and `off` log `maintenance.enabled` and
   `maintenance.disabled` (with the start time), so every maintenance is documented in Sentry Logs with its release.
2. **Changes of the internal checks reach Sentry.** `WatchHealthMessage` runs every 15 minutes, like the scheduler
   heartbeat, and is not recorded in `job_run`. When a check gets worse (`degraded` or `unhealthy`), it sends one
   warning event, grouped into one issue per check (fingerprint `health-check`, check name). The event carries the
   check name, its status and the internal short value (for example `overdue: kpi_daily (9 h)`), never personal,
   hospital or access data. A check that is healthy again logs `health.recovered`. The last status per check is kept
   in the app cache. The job does nothing without Sentry and during a maintenance; the maintenance check itself is
   never reported.
3. **The public payload stays slim.** `/health` keeps `status`, `checks.database` and `checks.storage`; only the
   status value `maintenance` is new.

## Consequences

**Positive:**

- A planned maintenance is visible in Sentry as such: an uptime issue whose response says `maintenance`, and the
  maintenance logs with their release.
- A failing check opens an issue that issue alerts can route, without anyone opening the admin dashboard.
- At most one event per check and change; no new public information.

**Negative:**

- A maintenance longer than the failure tolerance opens an uptime issue, which the operator resolves after the work.
- The app cache belongs to a release, so after a deploy a check that is still failing sends one more event into
  its existing issue.
- The watch runs in the scheduler worker. When the worker stops, it stops as well; the scheduler heartbeat covers
  that case.
- Issues of the watch are not resolved automatically; `health.recovered` in the logs tells when a check recovered.
- The switch and recovery logs are warnings, because only warnings of the main log channel reach Sentry.

This changes ADR 046 in one point: `/health` no longer answers 200 during a maintenance.
