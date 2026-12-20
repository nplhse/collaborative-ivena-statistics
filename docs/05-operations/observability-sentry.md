# Sentry (beta monitoring)

This application uses `sentry/sentry-symfony` for error monitoring, structured logs, and automatic performance tracing of HTTP requests, console commands, Doctrine queries and cache calls. Messenger messages are not traced: the bundle creates no transaction per message, and `messenger:consume` is excluded from console tracing by default, so a worker has no transaction at all. Failed messages still create error events. Long background jobs (closure rebuild, imports, projection rebuild) record their own transaction (see [Background job runs](#background-job-runs)).

## Environment variables

| Variable | Purpose |
|----------|---------|
| `SENTRY_DSN` | Sentry project DSN; leave empty to disable |
| `SENTRY_ENVIRONMENT` | Optional; falls back to `APP_ENV` (`local`, `dev`, `staging`, `beta`, `prod`) |
| `SENTRY_RELEASE` | Optional; falls back to `App\Kernel::APP_VERSION` (`app.version`) |
| `SENTRY_TRACES_SAMPLE_RATE` | Share of transactions to trace (`0.0`–`1.0`); applied by `SentryTracesSampler`, closure rebuilds are always sampled |
| `SENTRY_BROWSER_TRACES_SAMPLE_RATE` | Browser SDK (#974): share of page loads and Turbo navigations traced in the browser when the server did not decide (`0.0`–`1.0`, default `0.1`); a page load continues the trace of its request and keeps that decision |
| `SENTRY_ENABLE_LOGS` | Enable structured logs (`true` / `false`) |
| `SENTRY_DATA_LOCATION` | Optional: where Sentry stores the data, named in the cookie consent (`eu`, `us`, `self_hosted`); empty derives it from the DSN host (`*.de.sentry.io` = EU, other `sentry.io` hosts = US, anything else = self-hosted) |

For beta deployments, set a DSN, `SENTRY_ENVIRONMENT=beta`, and `SENTRY_TRACES_SAMPLE_RATE` between `0.2` and `1.0`. Keep the DSN empty locally and in CI; structured logs are disabled in the `test` environment.

## Integration

- **Bundle:** [`config/packages/sentry.yaml`](../../config/packages/sentry.yaml) — errors, HTTP/console/Doctrine/cache tracing, and structured logs. Automatic Twig tracing is off: it added one span per template and block (150–200 per page) and made up most of the span volume. Rendering is measured by one `view.render` span per top-level render instead (see [Request spans](#request-spans)). Cache calls are traced but not sent one by one: [`SentryCacheSpanSummary`](../../src/Shared/Infrastructure/Monitoring/Sentry/SentryCacheSpanSummary.php) replaces the cache spans (200–430 per request, mostly PropertyInfo lookups) by `cache.calls`, `cache.hits`, `cache.misses`, `cache.writes` and `cache.duration_ms` in the transaction's trace data. The duration adds up outermost cache calls only and includes computing missed values; spans created inside a cache call move up to the nearest remaining parent. Job runs keep their own span rules. The cache spans still count towards the SDK limit of 1,000 spans per transaction.
- **Monolog:** [`config/packages/monolog.yaml`](../../config/packages/monolog.yaml) — `sentry_logs_import` (`import` channel, info and above), `sentry_logs_closure_rebuild` (`closure_rebuild` channel, info and above) and `sentry_logs_main` (other channels, warning and above).
- **Sampling:** [`SentryTracesSampler`](../../src/Shared/Infrastructure/Monitoring/Sentry/SentryTracesSampler.php) — once a `traces_sampler` is set, Sentry ignores `traces_sample_rate`, so the sampler applies the global rate itself, returns `1.0` for the ops of every job-run profile (for example `closure.rebuild`) and `0.0` for the request routes in its `UNSAMPLED_ROUTES` list, whatever the HTTP method and even when an incoming trace header says the parent was sampled (#974). Only traces are affected: errors on these routes are still reported.

  | Route | Why it is not traced |
  |-------|----------------------|
  | `app_health` | Uptime checks |
  | `app_notification_poll` | Notification polling (ADR 016) |
  | `app_page_show` | CMS pages |
  | `app_blog_index`, `app_blog_category`, `app_blog_tag`, `app_blog_show`, `app_blog_rss` | Public blog (comments, `app_blog_comment_create`, stay traced) |
  | `app_locale_switch` | Language switch |
  | `app_robots_txt`, `app_xml_sitemap`, `app_sitemap` | Robots file and sitemaps |
  | `app_media_file` | Media files of the CMS |
  | `app_default` for guests | Public start page; the dashboard on the same route stays traced for signed-in users |

  A new public route that should not be traced goes into this list (and the table above).
- **Scrubbing:** [`SentryEventScrubber`](../../src/Shared/Infrastructure/Monitoring/Sentry/SentryEventScrubber.php) and [`SentryLogScrubber`](../../src/Shared/Infrastructure/Monitoring/Sentry/SentryLogScrubber.php) filter events, breadcrumbs, and log attributes before send.
- **Request context:** [`SentryRequestContextSubscriber`](../../src/Shared/Infrastructure/Monitoring/Http/SentryRequestContextSubscriber.php) sets `origin`, `request_id` (the audit log request id, also in the `X-Request-Id` response header) and, when a client or proxy sent a well-formed `X-Request-Id`, `upstream_request_id` early in the request, so even errors in the firewall carry them. Right after the firewall, before EasyAdmin builds its admin context, it adds `route`, `bounded_context` and the numeric user id, so errors raised while EasyAdmin resolves an entity carry the user as well (#2439). Error reports always carry the id. Performance transactions carry it only with the performance consent (`SentryTraceUserPolicy`, applied in `SentryBeforeSendCallback`); otherwise the user is removed from the transaction and it can be matched to a person only through `request_id` and the audit log ([usage-analytics.md](../04-features/analytics/usage-analytics.md#consent-version-and-the-performance-option)).
- **Live Components:** all of them share the route `ux_live_component`. [`SentryLiveComponentSubscriber`](../../src/Shared/Infrastructure/Monitoring/Http/SentryLiveComponentSubscriber.php) names the transaction `<METHOD> ux_live_component <Component>::<action>` (for example `POST ux_live_component AnalysisExplorerShell::render`) and sets the tags `live_component` and `live_action`; the default action, a plain re-render, is called `render`. Only components and actions that the Live Component bundle has accepted get a name, so the number of transaction names stays bounded.

## Request spans

Besides the automatic Doctrine spans, a request transaction carries a few manual spans that answer "what makes this request slow?". One span per logical block, never per row or item:

| Op | Where | Data |
|----|-------|------|
| `view.render` | [`SentryRenderSpanExtension`](../../src/Shared/Infrastructure/Monitoring/Sentry/SentryRenderSpanExtension.php), one per top-level Twig render: a page, a lazy frame, a Live Component re-render. Description: the template name. | — |
| `analysis.explorer.run` | `AnalysisExecution::execute`: normalisation, validation, query and the preparation of chart and table of one Explorer run | `analysis.data_source`, `analysis.row_dimension`, `analysis.column_dimension`, `analysis.metric`, `scope.type`, `period.type`, `hospital_id` (only for a single-hospital scope), `analysis.rows`, `analysis.outcome` (`ok` or the empty reason) |

Both become the current span while they run, so the queries and nested work inside them appear as their children. A parent's duration already contains its children: do not add up nested spans. If a template throws, the render span is ended with status `internal_error` when the kernel handles the exception.

New spans use [`SentrySpanTracer::trace()`](../../src/Shared/Infrastructure/Monitoring/Sentry/SentrySpanTracer.php) (a no-op without an active transaction). Use stable op names, and put only counts, fixed labels and numeric ids into the data. Each new data key must be added to the allowlist in `SentryEventScrubber`, otherwise it is dropped. Add a span only when a trace leaves a concrete question open; the Overview lazy frames, for example, are separate transactions already (`GET app_stats_overview_top_reports`, `GET app_stats_overview_self_benchmark`).

### Investigating a slow request

1. In Sentry, filter transactions by `route`, `bounded_context` or `live_component` and sort by p95.
2. Open a slow trace. The parent's duration already includes its children: compare `view.render`,
   `analysis.explorer.run` and the database spans with the gaps between them.
3. Check `cache.calls` and `cache.duration_ms` in the transaction data; a high value usually means cache misses
   that computed their value.
4. Use `request_id` to find the matching audit log entries and logs. Error reports carry the user id; a transaction
   only with the user's performance consent.
5. Record a confirmed slow path as an issue with the query or span and its share of the request
   (examples: #1193–#1197).

## Volume

Sentry plans limit transactions and spans per month; plan and quota are the operator's choice. With the
configuration above, the acceptance on 2026-11-14 (#951) measured, per request and without the transaction span itself:

| Request type | Spans per request |
|---|---|
| Public pages (start page, content pages, blog, login) | 0–20 |
| Logged-in statistics pages and lazy frames (Overview, Insights, Closure Analytics) | 10–90 |
| Analysis Explorer page and Live Component actions | 80–100 |
| Job runs (closure rebuild, import, projection rebuild) | a few dozen per run, always sampled |

Estimate for **1,000 requests per day**, most of them anonymous visits to public pages (assumed 90 % public with about
13 spans, 10 % logged-in with about 60 spans, so about 18 spans per request):

| `SENTRY_TRACES_SAMPLE_RATE` | Transactions per month | Spans per month |
|---|---|---|
| `1.0` | ≈ 30,000 | ≈ 550,000 |
| `0.5` | ≈ 15,000 | ≈ 275,000 |
| `0.2` | ≈ 6,000 | ≈ 110,000 |

Scale linearly with your own request count and share of logged-in use. Since #974 public pages, health checks and
notification polling are never sampled, so in practice only the logged-in share counts (about 10 % of the figures
above); errors and logs count against separate quotas. Knobs, from coarse to fine: the sample rate, the
`UNSAMPLED_ROUTES` list in `SentryTracesSampler`, and the tracing switches in `config/packages/sentry.yaml`.

## Browser tunnel and CSP reports

Everything the browser sends for Sentry goes through the application (#974), so Sentry never sees a visitor's IP
address and blockers do not drop it. [`SentryTunnelController`](../../src/Shared/UI/Http/Controller/SentryTunnelController.php)
answers two routes, both `404` while `SENTRY_DSN` is empty; [`SentryTunnel`](../../src/Shared/Infrastructure/Monitoring/Tunnel/SentryTunnel.php)
forwards to the host of `SENTRY_DSN`.

| Route | Who | Accepts | Limit |
|-------|-----|---------|-------|
| `POST /monitoring/tunnel` (`app_monitoring_tunnel`) | Signed-in users (`401` otherwise) | Envelopes of the browser SDK (`tunnel` option) whose header DSN is the project in `SENTRY_DSN` (same host, project and key; `400` otherwise), up to 512 KiB (`413`) | 60 per user and minute (`sentry_tunnel`) |
| `POST /monitoring/csp-report` (`app_monitoring_csp_report`, stateless) | Any browser | `application/csp-report` or `application/json` up to 32 KiB, reduced by [`CspReportSanitizer`](../../src/Shared/Infrastructure/Monitoring/Tunnel/CspReportSanitizer.php) (URLs without query string and fragment, no script sample, known fields only) | 20 per IP address and 10 minutes (`sentry_csp_report`, keyed hash) |

- Only the body is forwarded, with its content type: no cookies, no client headers, no `X-Forwarded-For`. Sentry sees
  the server's address; turn on **Prevent Storing of IP Addresses** in the project's security settings so it does not
  store that address on browser events either.
- The answer is Sentry's status with its `Retry-After` and `X-Sentry-Rate-Limits` headers, so the browser SDK backs
  off when the quota is reached. Over the application's own limit the answer is `429` with `Retry-After`.
- Sentry unreachable or answering `5xx`: `503` and the log `sentry.tunnel.forward_failed` (`kind`: `envelope` or
  `csp_report`, `reason`: `transport` or `status`, `status`) at **info** level, which stays local (the main channel
  sends warnings and above). Nothing is retried; it is never an error.
- Both routes are not traced (`SentryTracesSampler`) and not counted by the usage analytics.

## Browser SDK

JavaScript errors, page loads, Turbo navigations and Web Vitals from the browser (#974), with
[`@sentry/browser`](../../importmap.php) loaded through the importmap.

- **Who:** signed-in users whose cookie consent includes the error and performance measurement, given under the
  current texts (v3, [usage-analytics.md](../04-features/analytics/usage-analytics.md#consent-version-and-the-performance-option)),
  while `SENTRY_DSN` is set. Only then does [`SentryBrowserExtension`](../../src/Shared/UI/Twig/SentryBrowserExtension.php)
  render `<meta name="sentry-browser">` (DSN without the secret key of a legacy DSN, #2509, tunnel path, environment, release, sample rate, numeric user id, route
  name) together with the `sentry-trace` and `baggage` meta tags of the request. Public pages, guests and users
  without that consent load nothing; the tunnel answers them `403` as well.
- **Loading:** [`assets/lib/sentry-browser.js`](../../assets/lib/sentry-browser.js), started from `assets/app.js`,
  imports the SDK dynamically only when the meta tag is there (about 1.1 MB, 290 KB gzip, in 11 modules, cached with
  the asset versioning). AssetMapper cannot leave out the replay and feedback modules that the SDK imports; they are
  downloaded but never started. After a Turbo visit to a page without the meta tag (consent withdrawn, signed out)
  the SDK is closed.
- **What it sends**, all through `/monitoring/tunnel` ([above](#browser-tunnel-and-csp-reports)):
  - Errors (`sampleRate` 1.0) from the application's own scripts only (`allowUrls`: own origin); browser noise such as
    `ResizeObserver loop …` is ignored.
  - `pageload` and `navigation` transactions at `SENTRY_BROWSER_TRACES_SAMPLE_RATE`, named after the Symfony route
    (a Turbo navigation is renamed after the route of the new page once it is shown). A navigation starts on
    `turbo:visit`, before Turbo fetches the page, so it includes the fetch; URL changes without a Turbo visit (tabs,
    filters with `history.replaceState`) start none (#2586). Requests outside a page load or navigation, such as Turbo
    prefetches on hover and submitted forms, get no span, so they no longer appear as separate `GET <host>` or
    `POST <host>` transactions. A page load continues the
    trace of its request, so it is sampled exactly when the backend transaction is; requests to the own origin carry
    `sentry-trace` and `baggage`, so Turbo and Live Component requests join the trace.
  - Web Vitals as spans of the page load: `ui.webvital.lcp`, `ui.webvital.cls`, and `ui.interaction.*` for INP.
  - No Session Replay, no user feedback widget, no release health sessions, `sendDefaultPii: false`.
- **Privacy:** the numeric user id (covered by the consent), never a name or email address. URLs in the request,
  breadcrumbs, spans and trace data lose query string and fragment; path segments with digits or of 20 or more
  characters become `:id`, the segment after `user`/`users` becomes `:person`; the `Referer` header is removed.
  The SDK streams spans (`traceLifecycle: 'stream'`, the default of SDK 11): `beforeSendSpan` scrubs their name and
  their `url.*` attributes the same way and drops `url.query` and `url.fragment` (#2624); `beforeSendTransaction` is
  not called in this mode.
  - **User agent:** errors, transactions and Web Vitals carry the browser's user agent (browser, version, operating
    system), which the SDK adds itself. It stays on purpose, to tell browser-specific problems apart. Together with
    the numeric user id it is pseudonymous data and covered by the same consent.
  - **Geo data:** Sentry adds a country and region (`user.geo.*`) after receiving the data. As everything goes through
    the tunnel, Sentry derives them from the server's IP address, not the visitor's: they show where the server is
    and say nothing about users. They cannot be filtered in the application, because Sentry adds them after receipt.
- **Quota (Developer plan):** browser errors count against the 5,000 errors per month, transactions and Web Vitals
  against the spans. With the signed-in share of traffic and the default rate this is a small part of the quota;
  lower `SENTRY_BROWSER_TRACES_SAMPLE_RATE` first if spans run short.

### Reading Web Vitals and browser errors

The Developer plan has no Insights module (Web Vitals, frontend performance). Use **Explore → Traces** (span search)
instead; the attribute names are those of `@sentry/browser` 11.19:

| Question | Query | Aggregate, group by |
|----------|-------|---------------------|
| Largest Contentful Paint per page | `span.op:ui.webvital.lcp` | `p75(browser.web_vital.lcp.value)`, by `transaction` |
| Layout shift per page | `span.op:ui.webvital.cls` | `p75(browser.web_vital.cls.value)`, by `transaction` |
| Interaction to Next Paint | `span.op:ui.interaction.*` | `p75(browser.web_vital.inp.value)`, by `transaction` |
| Page load time | `span.op:pageload` | `p75(span.duration)`, by `transaction` |
| Slow navigations | `span.op:navigation` | `p95(span.duration)`, by `transaction` |

`transaction` is the route name (for example `app_stats_benchmarking`), the same name as the backend transaction
`GET app_stats_benchmarking`. JavaScript errors are issues with `platform:javascript`; their trace links to the
backend request. Budgets (Google's "good" thresholds): LCP ≤ 2.5 s, CLS ≤ 0.1, INP ≤ 200 ms.

## Metrics

Operational counters and distributions go to Sentry as metrics (`\Sentry\traceMetrics()`, #974), read in
**Explore → Metrics**. They count how often something happens; they never say to whom.

- **One way in:** [`OperationalMetrics`](../../src/Shared/Infrastructure/Monitoring/Metrics/OperationalMetrics.php)
  sends only metrics of [`MetricCatalog`](../../src/Shared/Infrastructure/Monitoring/Metrics/MetricCatalog.php), with
  their attributes reduced to the catalog: a value outside an attribute's list becomes `other`, an attribute outside
  the definition is dropped. Job names, rate limiters and spam reasons are checked as code identifiers (lower-case
  letters and `_`, no digits), so they cannot carry an id or text. Without `SENTRY_DSN` nothing happens; an error of
  the SDK is logged at debug level and never reaches the operation.
- **`before_send_metric`:** [`SentryBeforeSendMetricCallback`](../../src/Shared/Infrastructure/Monitoring/Sentry/SentryBeforeSendMetricCallback.php)
  drops metrics outside the catalog and removes what the SDK adds on its own: `user.id`, `user.name`, `user.email`
  and `server.address`. `sentry.environment` and `sentry.release` stay.
- **Never** a user, hospital, import or object id, a username, email address, URL, file name or free text, and no
  metric tells whether an account exists (a throttled notice to an existing account during registration is not
  counted for this reason).
- **Quota:** application metrics have their own quota (5 GB on the Developer plan). The counts are per run, per
  message or per refusal, not per row; rejected rows are summed per run and category.

| Metric | Kind | Attributes | Sent by |
|--------|------|------------|---------|
| `job.runs` | counter | `job` (job name, e.g. `closure_rebuild`, `allocation_import`), `status` (`succeeded`, `skipped`, `failed`, `abandoned`, `retrying`, `completed`, `partial`, `superseded`) | `JobRunRecorder::finish()`; `abandoned` from `abandonRunning()` |
| `job.run.duration` | distribution, ms | `job`, `status` | `JobRunRecorder::finish()` |
| `import.rows` | counter (rows) | `kind` (`allocation`, `closure`, `encounter`), `result` (`accepted`, `rejected`, `deduplicated`; for allocation imports also `other_hospital`, rows not imported because their IVENA short name belongs to another hospital, and `unknown_short_name`, imported rows whose short name belongs to no hospital, #2647) | `ImportRunTelemetry::end()` |
| `import.rejected_rows` | counter (rows) | `kind`, `reason` (`validation`, `row_type_unknown`, or the lower-case error code: `invalid_date`, `ref_not_found`, `invalid_enum`, `grouped_list_mismatch`, `interval_order`, `duration_mismatch`, `unknown_facility_kind`, `unknown_reason`, `unknown_care_level`, `hospital_mismatch`, `hospital_conflict`) | `ImportRunTelemetry::end()` from `ImportSummary::$rejectReasons` |
| `import.retries_exhausted` | counter | `kind` | `ImportRunTelemetry::retriesExhausted()` |
| `messenger.dispatched` | counter | `transport` (`async_priority_high`, `async_priority_low`, `async_mail`, `scheduler_default`, `failed`, `sync`) | `MessengerDispatchMetricSubscriber` (not for retries) |
| `messenger.messages` | counter | `transport`, `result` (`handled`, `retrying`, `failed`) | `MessengerMetricSubscriber` |
| `messenger.handling.duration` | distribution, ms | `transport` | `MessengerMetricSubscriber` |
| `messenger.queue.pending` | distribution | none | hourly queue sample (`messenger_queue_sample` job) |
| `messenger.queue.oldest_pending_age` | distribution, s | none | hourly queue sample: how long the oldest waiting message has waited |
| `notification.publish_failed` | counter | none | `DbalNotificationPublisher` |
| `notification.delivery_failed` | counter | `reason` (`recipient_unavailable`, `transport_failed`, `delivery_job_failed`) | `DeliverNotificationMessageHandler`, `NotificationDeliveryStatusSubscriber` |
| `mail.sent` | counter | none | `MailMetricSubscriber` (`SentMessageEvent`) |
| `mail.failed` | counter | none | `MailMetricSubscriber` (`FailedMessageEvent`, each failed attempt; retries in `messenger.messages` with `transport:async_mail`) |
| `statistics.explorer.runs` | counter | `data_source` (`allocations`, `hospitals`), `outcome` (`ok`, `unsupported`, `scope_forbidden`, `query_error`, `withheld`, `filtered`, `no_source`, `no_data`) | `AnalysisExecution::execute()` |
| `statistics.explorer.duration` | distribution, ms | `data_source`, `outcome` | `AnalysisExecution::execute()` |
| `statistics.projection_cache` | counter | `query` (name of the cached query before the first dot, e.g. `overview_dashboard_metrics`, `scope_cases`, `closure_volume_burden`, `closure_overview`, `closure_metrics`), `result` (`hit`, `miss`) | `ProjectionResultCache::get()`, `ClosureVolumeBurdenCache::burden()`, `ClosureOverviewCache` |
| `statistics.comparison_rule` | counter | `result` (`shown`, `withheld`) | `ComparisonPrivacyGate::isWithheld()`, once per distinct check of a request; administrators are exempt and not counted. Withheld Explorer results are `statistics.explorer.runs` with `outcome:withheld` |
| `export.requests` | counter | `export` (`allocations`, `explorer_table`, `top_list`, `closure_analytics`, `data_request`, `personal_data`, `import_source_file`), `result` (`delivered`, `blocked`, `not_found`, `refused`, `failed`) | [`ExportMetrics`](../../src/Shared/Infrastructure/Monitoring/Metrics/ExportMetrics.php): streamed CSV exports count when the stream is written or breaks off; rate-limited exports are `security.rate_limited` |
| `export.data_request.runs` | counter | `status` (`available`, `blocked`, `failed`) | `DataRequestReleaseService::execute()` |
| `export.data_request.duration` | distribution, ms | `status` | `DataRequestReleaseService::execute()` |
| `review.decisions` | counter | `area` (`indication`, `encounter_assignment`, `hospital_assignment_request`, `data_request`), `action` (e.g. `approve_match`, `reject_match`, `not_matchable`, `ignore`, `reopen`; `assigned`, `deferred`; `reject`, `approve_as_access_grant`, `approve_as_ownership`; `vote_approve`, `vote_revision`, `vote_reject`, `vote_veto`, `return`, `declare_exclusion`, `resolve_stall`) | the review services; an encounter decision only when it was taken |
| `review.data_request.rounds` | counter | `outcome` (`approved`, `revision_requested`, `rejected`, `quorum_missed`, `vetoed`, `cancelled`) | `DataRequestReviewService` |
| `reference_data.imported_rows` | counter (rows) | `catalog` (catalog type, e.g. `dispatch_area`, `department`, `indication_normalized`) | `ReferenceCatalogImportApplier::apply()` |
| `security.login_failed` | counter | `reason` (`invalid_credentials`, `throttled`, `locked`, `other`) | `LoginFailureSubscriber` |
| `security.rate_limited` | counter | `limiter` (rate limiter or bucket name: `register`, `reset_password_request`, `login_link_request`, `login_link_request_identifier`, `two_factor_code`, `feedback_submit`, `anonymous_ip`, `anonymous_email`, …) | `ClientRateLimit`, `LoginLinkController`, `TwoFactorFailureThrottlingListener`, `FeedbackSpamRejectLogger` |
| `feedback.spam` | counter | `decision` (`rejected`, `quarantined`), `reason` (spam reason of `FeedbackSpamChecker`, e.g. `contains_url`, `submitted_too_fast`, or `spam_score`) | `FeedbackSpamRejectLogger`, `RecordFeedbackHandler` (one count per reason) |

### Alerts and dashboard (to set up in Sentry)

The Developer plan has issue alerts but no anomaly detection. Suggested signals and conditions:

| Alert | Signal | Condition |
|-------|--------|-----------|
| Failed import runs | `job.runs` with `job:allocation_import` or `job:closure_import`, `status:failed`; also log `import.run.retries_exhausted` | count > 0 in 1 hour |
| Abandoned closure rebuilds | `job.runs` with `job:closure_rebuild`, `status:abandoned` | count > 0 in 1 day |
| Failed background jobs | `job.runs` with `status:failed` | count > 0 in 1 hour, by `job` |
| Mail delivery failing | `notification.delivery_failed` with `reason:transport_failed`, or `messenger.messages` with `transport:async_mail`, `result:failed` | count > 0 in 1 hour |
| Queue stalled | `messenger.queue.oldest_pending_age` | max > 1800 s |
| Throttling spike | `security.rate_limited` and `security.login_failed` with `reason:throttled` | count > 50 in 1 hour |
| Spam wave | `feedback.spam` | count > 20 in 1 day |
| Slow analyses | `statistics.explorer.duration`; other analysis pages through their transactions (`transaction:"GET app_stats_benchmarking"` etc.) | p95 > 5,000 ms in 1 hour |
| Failing exports | `export.requests` with `result:failed`, `export.data_request.runs` with `status:failed` | count > 0 in 1 hour |

Dashboard "platform health": `job.runs` by `job` and `status`, `job.run.duration` p95 by `job`, `import.rows` by
`result`, `import.rejected_rows` by `reason`, `messenger.messages` by `transport` and `result` against
`messenger.dispatched`, `messenger.queue.oldest_pending_age` max, `mail.sent` against `mail.failed`,
`security.login_failed` by `reason`, `security.rate_limited` by `limiter`, `feedback.spam` by `decision`,
`statistics.explorer.duration` p95 by `data_source`, `statistics.projection_cache` hit share by `query`,
`statistics.comparison_rule` by `result`, `export.requests` by `export` and `result`, `review.decisions` by `area`.

## CSP violation reports

CSP is configured separately via Nelmio (enforced in prod since v0.4.5-beta, #580). Violations reach Sentry through the application ([above](#browser-tunnel-and-csp-reports)) and appear under **Issues**, not Logs. Setup, policy, verification, and triage: [content-security-policy.md](content-security-policy.md).

## Issues vs. logs

- **Issues:** unhandled exceptions and PHP errors via the error listener.
- **Logs:** structured Monolog entries in Sentry Logs; domain keys live in the log message (for example `import.summary`).

## Expected HTTP exceptions

Normal 404 and 403 responses are not application defects. They are filtered by **exception type** in [`config/packages/sentry.yaml`](../../config/packages/sentry.yaml) (`ignore_exceptions`), not by HTTP status code.

| Exception | Why it is ignored |
|-----------|-------------------|
| `NotFoundHttpException` | Expected 404 for missing resources or unknown routes |
| `AccessDeniedHttpException` | HTTP 403 thrown directly (for example onboarding) or after Security wraps an access denial |
| `AccessDeniedException` | Expected authorization failure (`denyAccessUnlessGranted()`, voters, `createAccessDeniedException()`) |

Sentry’s error listener runs at priority **128**, before Symfony Security’s exception listener (priority **1**) wraps `AccessDeniedException` as `AccessDeniedHttpException`. Both types must therefore be listed; ignoring only the HTTP wrapper would still report the original security exception.

An admin URL of an entity that no longer exists (EasyAdmin's `EntityNotFoundException`, for example an old link to a deleted account) is an expected outcome as well: [`MissingAdminEntityRedirectSubscriber`](../../src/Admin/UI/Http/MissingAdminEntityRedirectSubscriber.php) redirects to the list of that CRUD with a flash message before Sentry's error listener runs, or turns it into a `NotFoundHttpException` when the list cannot be resolved (#2439).

Unexpected errors inside voters, permission services, or other authorization logic (`RuntimeException`, `TypeError`, …) are **not** ignored and remain visible in Sentry. Authentication failures (`AuthenticationException`) are also not filtered.

## Import log keys in Sentry

| Message | Sent to Sentry |
|---------|----------------|
| `import.summary` | yes |
| `import.not_found` | yes |
| `import.failed` | yes |
| `import.failed.precondition` | yes |
| `import.abort.unexpected` | yes |
| `import.abort.flush_failed` | yes |
| `import.rejects.cleared` | yes |
| `import.reject_file.deleted` | yes |
| `import.source_file.deleted` | yes |
| `import.file.delete_failed` | yes |
| `import.run.summary` | yes (allowlisted attributes only) |
| `import.run.threshold_exceeded` | yes (allowlisted attributes only) |
| `import.run.retries_exhausted` | yes (allowlisted attributes only) |
| `import.cycle_overdue` | yes (hospital id and day counts, #770) |
| `import.other_hospital_rows` | yes (warning, one per allocation or closure run whose file holds rows of other hospitals or unknown IVENA short names: import id, import `type`, hospital id, `other_hospitals` as `hospital id:rows` pairs, `other_hospital_records`, `unknown_names`, `unknown_name_records`; no hospital or short names, #2647, #2669) |
| `reject.row_rejected` | no (local only) |
| `reject.row_type_unknown` | no (local only) |
| `closure.import.summary` | yes (one per closure import run: `total`, `ok`, `rejected`) |
| `closure.reject.*` | no (local only, #1577) |

Per-row reject logs stay in `var/log/import.*.log` or, in production, on stderr (JSON). Sentry receives one summary
per run instead (`import.summary`, `closure.import.summary`); the rejected rows themselves are in the reject file of the
import.

## Background job runs

Long-running background jobs share one run log and one set of telemetry rules ([ADR 018](../02-architecture/decisions/018-job-run-monitoring.md)). Every scheduler job writes the same run log, without its own Sentry transaction; see [messenger-monitoring.md](messenger-monitoring.md#scheduler-jobs-in-the-run-log) ([ADR 019](../02-architecture/decisions/019-messenger-monitoring.md)). Old rows are deleted by the daily `monitoring_retention` job (routine runs after 180 days, all others after 730).

- **Database:** one row per run and attempt in `job_run`: `job`, `triggered_by`, `status` (`running` / `succeeded` / `skipped` / `failed` / `abandoned`, imports add their own), `attempt`, import / import run / hospital ids, the Messenger `correlation_id` (#2701), start and end (`TIMESTAMPTZ`), `duration_ms`, `peak_memory_bytes`, `thresholds_exceeded`, `error_class`, `error_message` (local only) and job-specific counters in `metrics` (`jsonb`). It is the long-term record for comparing runs, independent of Sentry retention. Writing it never fails the job; a failed write logs `job_run.record_failed`.
- **Sentry transaction** per run, kept off the scope, so Doctrine query spans stay with the surrounding worker or console transaction. The ops of every job are sampled at 100 % by [`SentryTracesSampler`](../../src/Shared/Infrastructure/Monitoring/Sentry/SentryTracesSampler.php); everything else keeps `SENTRY_TRACES_SAMPLE_RATE`.
- **Thresholds** per job in `config/packages/app.yaml` under `app.job_runs.<job>` (`slow_seconds`, `long_seconds`, `memory_mb`). A missing value is not checked; a job without values only records its runs.
- **Allowlist:** each job registers a [`JobRunSentryProfile`](../../src/Shared/Infrastructure/Monitoring/JobRun/JobRunSentryProfile.php) (transaction, sampled ops, span op prefix, log prefixes, allowed keys). [`SentryJobRunFilter`](../../src/Shared/Infrastructure/Monitoring/Sentry/SentryJobRunFilter.php) applies it in `before_send_transaction` and `before_send_log`: ids, counts, durations and fixed labels only. Foreign spans (for example SQL), span descriptions, unknown keys and free-text strings are dropped. Every job also keeps the Messenger correlation id (`correlation_id`, tag `messenger.correlation_id`; see [messenger-monitoring.md](messenger-monitoring.md#following-one-run-by-its-correlation-id)).

Compare runs of one job:

```sql
SELECT started_at, triggered_by, status, duration_ms / 1000 AS s,
       peak_memory_bytes / 1048576 AS mb, thresholds_exceeded, metrics
FROM job_run
WHERE job = 'closure_rebuild'
ORDER BY started_at DESC
LIMIT 20;
```

### Job runs in the admin area

Admins (`ROLE_ADMIN`) find the runs without SQL under **Admin → System → Monitoring → Job runs** (`/admin/job-run`). The list is read-only; nothing in the UI writes `job_run`.

- **List:** newest first, 50 per page. Columns: start, job, trigger (badge), status (badge), duration, peak memory and exceeded thresholds; attempt, hospital and import are on the detail page. Duration and peak memory can be sorted to find the slowest or largest runs.
- **Filters:** job, status, trigger, hospital, start time (before, after, between), thresholds exceeded (yes / no), import id, import run id and correlation id. The hospital filter matches `hospital_id`; closure rebuilds keep their hospitals in `metrics.hospital_ids` and are not found by it.
- **Shortcuts:** failed runs, runs with exceeded thresholds, runs of the last 24 hours.
- **Detail:** all columns, the error class and message of a failed run, and `metrics` as a table with labels and readable values (phase times of imports, rows and materialized view refresh of projection rebuilds, passes and partitions of closure rebuilds). Links lead to the other attempts of the same import run, to all runs of the import and to all runs of the job.
- **From an import:** the import's detail page in admin links to its runs ("Job runs"), which covers the import attempts and the projection rebuild of that import.

The admin list reads the table through the read-only entity `JobRun`; job, trigger and status are plain strings, so a value without a label is shown as stored.

Before relying on this in production, confirm the Sentry organisation's data region (EU) and that the DPA covers operational telemetry with hospital ids.

### Closure rebuild

Every closure volume rebuild run ([`ClosureRebuildTelemetry`](../../src/Statistics/ClosureAnalytics/Infrastructure/Monitoring/ClosureRebuildTelemetry.php)) records:

- **`job_run`** with job `closure_rebuild`, trigger `console` / `messenger` / `scheduler`. `metrics`: `full`, `hospital_ids`, `passes`, `events`, `partitions`, `hours_written`, `publish_ms`, `requests`, `queries`, `reference_window`. A row still `running` when the next run takes the lock belongs to a dead process and is marked `abandoned`.
- **Sentry transaction** `closure_rebuild` (op `closure.rebuild`) with spans `closure.rebuild.analysis`, `.pass`, `.late_claim`, `.hospital`, `.partition` and `.publish`.
- **Logs** on the `closure_rebuild` channel: `closure_rebuild.summary` (info, one per run), `closure_rebuild.threshold_exceeded` (warning), `closure_rebuild.failed` (error, class only), `closure_rebuild.run_abandoned` (warning). Locally they go to `var/log/closure_rebuild.<env>.log`, in production to stderr (JSON), and to Sentry Logs.

Thresholds (`app.job_runs.closure_rebuild`), reported in `threshold_exceeded` and as transaction tag `threshold_exceeded`:

| Threshold | Value | Label |
|-----------|-------|-------|
| Duration | > 30 min | `slow` |
| Duration above the former lock TTL | > 2 h | `long_run` |
| Peak memory (worker limit 256 MB) | > 200 MB | `memory` |
| More than one pass (in code) | > 1 | `passes` |

Its profile ([`ClosureRebuildSentryProfile`](../../src/Statistics/ClosureAnalytics/Infrastructure/Monitoring/ClosureRebuildSentryProfile.php)) covers the `closure_rebuild` transaction and `closure_rebuild.*` / `closure_volume.*` logs. No hospital or department names, no closure periods (partition spans carry no week), no error messages.

### Imports

Every attempt of an allocation, closure or encounter import run ([`ImportRunTelemetry`](../../src/Import/Infrastructure/Monitoring/ImportRunTelemetry.php)) records:

- **`job_run`** with job `allocation_import`, `closure_import` or `encounter_import`, the trigger of the import run (`upload`, `console`, `batch_requeue`, `reprocess`, `bulk_reprocess`), `import_id`, `import_run_id`, `hospital_id` and `attempt`. Status: `completed`, `partial`, `failed`, `superseded` or `retrying` (a retryable error; Messenger retries the same import run, which becomes the next attempt). A row still `running` when the next attempt of the same import run starts belongs to a dead worker and is marked `abandoned`. `metrics`: `rows_total`, `rows_ok`, `rows_rejected`, `rows_deduplicated` (allocation and encounter, taken from the evaluated import; for encounters the visits already imported), `chunks`, `read_ms`, `map_ms`, `persist_ms`. Encounter imports (`ImportEncountersMessageHandler`, Encounter context) read the file with their own importer, so they record the row counters only, without `chunks` and phase times. `import_run` stays the domain record of the run.
- **Sentry transaction** `import_run` (op `import.allocations` / `import.closures` / `import.encounters`) with spans `import.cleanup`, `import.profile` (closure hospital scan), `import.rows`, `import.deduplicate` and `import.finish`; encounter imports have `import.cleanup`, `import.rows` (without phase spans) and `import.finish`. Below `import.rows`, the spans `import.read`, `import.map` and `import.persist` carry the **summed** time of each phase (`summed: true`): reading and parsing the file, detecting and mapping rows, and flushing chunks plus writing rejected rows. They are laid out one after another, so the waterfall shows the share of each phase, not when it happened.
- **Logs** on the `import` channel: `import.run.summary` (info, one per attempt), `import.run.threshold_exceeded` (warning) and `import.run.retries_exhausted` (warning).
- **Retries exhausted:** when Messenger gives up on the message, `ImportRunRetriesExhaustedSubscriber` ends the import run as failed and the last attempt in `job_run` changes from `retrying` to `failed`. The job comes from the import type the message names (`ImportRunMessageInterface::getImportType()`). Its Sentry transaction was already sent with `retrying`, so `import.run.retries_exhausted` (run, import run and import id, job, attempt) is the signal for alerts.

Thresholds (`app.job_runs.allocation_import` / `closure_import`, see [Measured runs](#measured-runs)): `slow` above 120 s, `long_run` above 15 min (allocation) / 10 min (closure), `memory` above 200 MB. `encounter_import` has no thresholds yet: it only records its runs until runs on production data have been measured (ADR 018), then `app.job_runs.encounter_import` gets values. `attempts` is reported for every attempt after the first. Messages without a run id (legacy) are not recorded.

Compare the phases of the slowest allocation imports:

```sql
SELECT started_at, import_id, status, duration_ms / 1000 AS s,
       (metrics->>'rows_total')::int AS rows,
       metrics->>'read_ms' AS read_ms, metrics->>'map_ms' AS map_ms, metrics->>'persist_ms' AS persist_ms,
       peak_memory_bytes / 1048576 AS mb
FROM job_run
WHERE job = 'allocation_import'
ORDER BY duration_ms DESC NULLS LAST
LIMIT 20;
```

### Allocation stats projection rebuild

Every rebuild of the allocation stats projection for one import ([`AllocationProjectionRunTelemetry`](../../src/Statistics/Infrastructure/Monitoring/AllocationProjectionRunTelemetry.php), Messenger handler `RebuildAllocationStatsProjectionHandler`) records:

- **`job_run`** with job `allocation_projection_rebuild`, trigger `messenger`, `import_id` and `hospital_id`; status `succeeded` or `failed` (the error is rethrown, so Messenger retries it as a new row). A row still `running` for the same import when the message is redelivered belongs to a dead worker and is marked `abandoned`. `metrics`: `rows_deleted`, `rows_written`, `mv_refreshed` and the time per step (`change_detection_ms`, `delete_ms`, `insert_ms`, `closure_request_ms`, `mv_refresh_ms`).
- **Sentry transaction** `allocation_projection_rebuild` (op `projection.allocation_stats`, sampled at 100 %) with spans `projection.change_detection`, `projection.delete`, `projection.insert`, `projection.closure_request` and `projection.mv_refresh` (only when the import brings a new hospital).
- **Logs** on the `projection_rebuild` channel: `projection_rebuild.summary` (info, one per run), `projection_rebuild.threshold_exceeded` (warning), `projection_rebuild.failed` (error, class only). Locally in `var/log/projection_rebuild.<env>.log`, in production on stderr (JSON) and in Sentry Logs.

The console rebuild of every import (`app:statistics:rebuild-projection`) is one run with job `allocation_projection_full_rebuild`, trigger `console` and no import id, so it is compared and limited apart from the rebuilds per import. Its spans are `projection.truncate`, `projection.rebuild_imports` and `projection.mv_refresh`; below `projection.rebuild_imports`, `projection.delete` and `projection.insert` carry the **summed** time of all imports (`summed: true`), like the phase spans of imports. `metrics` add `imports`, `truncate_ms` and `rebuild_imports_ms`; rows are summed over all imports. A failed materialized view refresh fails the run. A full rebuild still `running` when the next one starts is marked `abandoned`.

A failed refresh of the overview views after an import does not fail that run: `mv_refreshed` stays `false`, the warning `statistics_materialized_view.refresh_deferred` names the views, and the message `RefreshOverviewMaterializedViews` retries the refresh (#578, [projection and materialized views](../04-features/statistics/projection-and-materialized-views.md#automatic-materialized-view-refresh)). The daily job `statistics_mv_consistency` logs `statistics_materialized_view.drift` (warning, view names only) when a view no longer matches the projection, and fails when its refresh fails.

`app:import:start` only dispatches the import message, so its runs are recorded by the worker with trigger `console` (see Imports).

Thresholds (see [Measured runs](#measured-runs)): per import (`app.job_runs.allocation_projection_rebuild`) `slow` above 30 s and `long_run` above 5 min; full rebuild (`allocation_projection_full_rebuild`) `slow` above 10 min and `long_run` above 30 min; `memory` above 200 MB for both.

### Measured runs

Thresholds were derived on 2026-10-25 from a copy of the development database (same data as production), in `prod` mode without debug, each run in a fresh worker (`messenger:consume --limit=1 --memory-limit=256M`). Durations on production hardware may differ; adjust `app.job_runs` once `job_run` holds production runs (query below).

| Job | Runs | Duration | Peak memory | Threshold `slow` / `long_run` |
|-----|------|----------|-------------|-------------------------------|
| `allocation_import` | 6 (1,882–9,772 rows) | 5–23 s; all imports since 2021: p95 32 s | 44 MB | 120 s / 15 min |
| `closure_import` | 2 (13,130 and 15,187 rows) | 15–16 s | 38–40 MB | 120 s / 10 min |
| `allocation_projection_rebuild` | 12 | 0.7–2.4 s | 26 MB | 30 s / 5 min |
| `allocation_projection_full_rebuild` | 1 (1,094 imports, 2.29 M rows) | 131 s (insert 123 s) | 22 MB | 10 min / 30 min |
| `closure_rebuild` | 22 + 1 | per hospital p95 562 s, full max 1,586 s | 106 MB | 30 min / 2 h (unchanged) |

`memory` is 200 MB for every job: a warning below the worker limit of 256 MB, far above the measured peaks.

In allocation imports, persisting takes 60–70 % of the row loop, mapping about 20 %, reading about 6 %.

**Overhead:** the same imports with the code before #693 and with telemetry, alternating, two rounds for the largest and the smallest import:

| Import | Rows | Without telemetry | With telemetry |
|--------|------|-------------------|----------------|
| 995 | 9,772 | 21.2 s / 18.7 s | 20.6 s / 18.0 s |
| 1123 | 1,882 | 4.1 s / 3.7 s | 3.9 s / 3.4 s |
| 1118 | 6,591 | 12.4 s | 12.4 s |
| 941 | 6,439 | 12.2 s | 11.7 s |
| 1116 (closure) | 13,130 | 14.2 s | 14.6 s |
| 1117 (closure) | 15,187 | 16.3 s | 16.0 s |

The differences go both ways and stay within the run-to-run variation, so the overhead is not measurable. Without a DSN the Sentry SDK does not record spans; with a DSN the cost is a few hundred spans per run, sent after the run.

Check the thresholds against production runs:

```sql
SELECT job, count(*) AS runs,
       percentile_cont(0.95) WITHIN GROUP (ORDER BY duration_ms) / 1000 AS p95_s,
       max(duration_ms) / 1000 AS max_s,
       max(peak_memory_bytes) / 1048576 AS max_mb,
       count(*) FILTER (WHERE thresholds_exceeded IS NOT NULL) AS exceeded
FROM job_run
WHERE started_at > now() - interval '30 days' AND status <> 'running'
GROUP BY job
ORDER BY job;
```

### Alert rules (Sentry UI)

Every job transaction carries the tags `status` and `threshold_exceeded` (`none` or a comma list of `slow`, `long_run`, `memory`, `passes`, `attempts`), so metric alerts on transactions cover all jobs. Configure in Sentry for environment `beta` / `prod`:

| Alert | Type | Filter | Condition |
|-------|------|--------|-----------|
| Threshold exceeded | Performance / Transactions | `transaction:[closure_rebuild,import_run,allocation_projection_rebuild] !threshold_exceeded:none` | `count()` > 0 in 1 h |
| Failed run | Performance / Transactions | `transaction:[closure_rebuild,import_run,allocation_projection_rebuild] status:failed` | `count()` > 0 in 1 h |
| Failure rate | Performance / Transactions | `transaction:import_run` | `failure_rate()` > 10 % in 1 day |
| Slow trend | Performance / Transactions | `transaction:import_run` (and per transaction) | `p95(transaction.duration)` above twice the `slow` threshold in 1 day |
| Logs (if the plan offers log alerts) | Logs | `message:*.threshold_exceeded`, `message:import.run.retries_exhausted`, `message:closure_rebuild.failed` / `message:projection_rebuild.failed` | any in 1 h |
| Overdue upload (if the plan offers log alerts) | Logs | `message:import.cycle_overdue` | any in 1 day |

`threshold_exceeded` containing `long_run` means a run took longer than the former lock TTL (closure rebuild) or far longer than any measured run of its job (imports and projection rebuilds, still well within the worker's `--time-limit=3600`). An import status `retrying` is not a failure. When the retries of an import are exhausted, the last attempt becomes `failed` in `job_run` and `import.run.retries_exhausted` is logged; alert on it like on a failed run (log alert `message:import.run.retries_exhausted`). Every retried attempt also reports `attempts` in `threshold_exceeded`.

Unhandled exceptions of a failed run still create a regular issue. "No completed import within the expected cycle" is not a run alert: the daily job `import_cycle_check` logs `import.cycle_overdue` for each overdue hospital, every day until it uploads again ([upload cycle check](../04-features/import/import-pipeline.md#upload-cycle-check)). Group the alert by `hospital_id` and look the hospital up in the admin hospital list, which shows the same "Upload overdue" badge.

## Privacy

Request bodies and email addresses are not sent to Sentry. Log attributes that contain paths, raw data, or reject payloads are filtered or truncated before send.

- **URLs without query string:** query string and fragment are cut from `request.url`, from the `referer` header, from span and trace data (`http.url`, `url.full`) and from the description of `http.*` spans. Statistics filters, tokens or email addresses in a URL never leave the system.
- **Path templates for the current request** (#2509): in these URLs the path of the request being handled is replaced by its route parameters as placeholders, for example `/reset-password/reset/{token}`, `/import/upload/{token}/discard` or `/explore/user/{username}` ([`SentryRequestPath`](../../src/Shared/Infrastructure/Monitoring/Sentry/SentryRequestPath.php), recorded right after routing). Other URLs, such as a `referer` of another page, keep their path. A request without a route (404, an error before routing) keeps its path as well, so it stays visible what was requested.
- **Trace and span data allowlist:** on request and console transactions and on error events, `contexts.trace.data` and span data keep only `http.request.method`, `http.response.status_code`, `http.flavor`, `http.url`, `url.full`, `route`, `net.host.name`, `net.host.port`, `db.system`, the cache summary keys, the data keys of the [request spans](#request-spans) and keys starting with `sentry.` or `thread.`; other span keys are replaced by `[Filtered]`. Job runs use the allowlist of their profile instead (see [Background job runs](#background-job-runs)).
- **Database values:** SQL is sent with placeholders; bound parameters are not collected (`send_default_pii: false`, no `data_collection` option). Prepare spans are not recorded (`ignore_prepare_spans`), only the execution of each statement.
- **Values in error messages** (#1577): PostgreSQL quotes the offending values in constraint errors, and DBAL keeps
  them in the exception message (`DETAIL:  Key (email)=(…) already exists.`, `Failing row contains (…)`).
  `SentryEventScrubber::scrubMessage()` replaces them by `[Filtered]` (column and constraint names stay) and cuts
  messages to 1,024 characters. It applies to exception values, the event message (a formatted message with
  parameters is dropped, only the template stays), breadcrumb messages, the body of a log and every string in extra
  data, contexts and log attributes, so also the `message` key of logs that pass on `$e->getMessage()`.
- **Exact keys:** `ip`, `client_ip`, `user_agent` and `raw_value` are always filtered. They match only as whole keys,
  as `ip` would otherwise also hit `recipient_id` or `description`.
- **Failed sign-ins are not sent** (`security.login.*`, `security.login_link.*`): the application watches them itself
  (#1487). They stay in the `security` log channel (stderr as JSON in production).
- **Users:** the numeric user id only, never a username, name, email address or IP address. Error reports of the server always carry it; performance transactions only with the performance consent of the cookie preferences, which is only offered while Sentry is used. The browser sends nothing without that consent under the current texts ([Browser SDK](#browser-sdk)), and everything it sends goes through the application, so Sentry does not see the visitor's IP address (the geo data Sentry adds to browser data is that of the server). The user agent is not filtered: error reports of the server keep the `User-Agent` header of the request (Sentry shows browser and operating system from it), also without consent, and the browser data carries it as well ([Browser SDK](#browser-sdk)). Operators who use Sentry should name it as a processor in their privacy policy.

## Local smoke test

In `dev` or `staging`, with a DSN configured, `GET /_debug/sentry/test` triggers a controlled exception.

## Verifying in Sentry

1. **Errors:** after the smoke test, expect a new issue with environment, release, and tags `route` / `bounded_context`.
2. **Logs:** Explore -> Logs with filters such as `message:import.summary` or `level:error`.
3. **Performance:** HTTP requests and console commands appear as transactions with Doctrine and cache spans; job runs as their own transactions. Messenger messages and `messenger:consume` have none.
4. **Privacy:** event and log details should not include request bodies or unnecessary personal data.

## Uptime monitoring

The Symfony SDK (`sentry/sentry-symfony`) sends errors, logs, and traces **from the app to Sentry**. It does **not** poll URLs. For reachability checks, configure **Sentry Uptime Monitoring** (or another external HTTP monitor) in the Sentry UI — no application code required.

### Setup (Sentry UI)

1. Open **Alerts** → **Uptime Monitors** → create monitor.
2. URL: `<DEFAULT_URI>/health` (same value as `DEFAULT_URI` in `shared/.env.local`).
3. Interval: e.g. every minute (production) or every 5 minutes.
4. Expected HTTP status: **200**; keep the failure tolerance of 3 failed checks in a row.

During a planned maintenance `/health` answers 503 with `"status": "maintenance"`
([ADR 056](../02-architecture/decisions/056-health-status-in-sentry.md)). A maintenance longer than the failure
tolerance therefore opens an uptime issue whose failed checks show `maintenance`; resolve it after the work. Every
switch is logged as `maintenance.enabled` and `maintenance.disabled` (with `since`, the start time) in Sentry Logs,
together with the release.

## Health watch

The checks of `/health` that are not public (Messenger, scheduler jobs, media, two-factor key, research export) reach
Sentry through the health watch (#2588, [ADR 056](../02-architecture/decisions/056-health-status-in-sentry.md)). Every
15 minutes (UTC, with the heartbeat) the scheduler sends `WatchHealthMessage`;
[`HealthWatchMessageHandler`](../../src/Shared/Infrastructure/Monitoring/Sentry/HealthWatchMessageHandler.php) runs
the health checks and compares each check with its last status in the app cache.

- **A check gets worse** (`degraded`, or `unhealthy` after `degraded`): one warning event with the message
  `Health check <check> is <status>`, the tags `health.check` and `health.status` and the internal value as extra
  `value` (for example `overdue: kpi_daily (9 h)`). The fingerprint is `health-check` plus the check name, so each
  check has one issue. Route it with an issue alert, for example on the tag `health.check`.
- **A check is healthy again:** the log `health.recovered` (warning, with `check`). The issue stays open until it is
  resolved.
- **No change:** nothing is sent. After a deploy the cache is empty, so a check that still fails sends one more event
  into its issue.
- The `maintenance` check is never reported, and nothing runs during a maintenance or without `SENTRY_DSN`. A failing
  report logs `sentry.health_watch.failed` (warning) and never fails the scheduler. The watch is not recorded in
  `job_run`.

## Scheduler heartbeat

The only Sentry **cron monitor** (#974; the Developer plan allows very few): `scheduler-heartbeat`. Every 15 minutes
(UTC) the scheduler sends `SchedulerHeartbeatMessage`; the worker that consumes `scheduler_default` handles it, and
[`SchedulerHeartbeatMessageHandler`](../../src/Shared/Infrastructure/Monitoring/Sentry/SchedulerHeartbeatMessageHandler.php)
sends an `ok` check-in. A check-in therefore proves both the scheduler and the worker.

- The check-in carries the monitor config (`*/15 * * * *`, UTC, margin 10 minutes, maximum runtime 5 minutes,
  issue after 2 missed check-ins, recovery after 1), so Sentry creates and updates the monitor itself; nothing to set
  up by hand. An issue opens after about 40 minutes without the scheduler or its worker; route it with an issue alert.
- Without `SENTRY_DSN` nothing is sent. A failing check-in logs `sentry.heartbeat.failed` (warning) and never fails
  the scheduler. The heartbeat is not recorded in `job_run`.
- Individual jobs stay visible through the run log in the admin area and the `job.runs` metric with `status:failed`
  ([Metrics](#metrics)); they get no monitor of their own.

## Releases and deploys

After a successful deploy, the Deployer task `sentry:release` ([`deploy.php`](../../deploy.php)) creates the release
in Sentry with the deployed commit and adds a deploy (environment, start and end time). The release name is what the
application reports: `SENTRY_RELEASE` from `shared/.env.local`, else `App\Kernel::APP_VERSION`; the environment is
`SENTRY_ENVIRONMENT`, else `prod`.

- It runs on the machine that deploys and needs `SENTRY_AUTH_TOKEN`, `SENTRY_ORG` and `SENTRY_PROJECT` in that
  machine's environment, plus `SENTRY_URL` for Sentry's EU region (`https://de.sentry.io`). The token stays there;
  it is never written to the server. Scopes: `project:releases` (and `org:read`).
- Commits are linked only when the Sentry organization has the GitHub integration for this repository; otherwise
  the release is created without them.
- Without the variables the task only prints a note; a failing request only warns. Marking a release never fails
  a deploy.

## Proactive error alerts (beta)

Uptime checks detect availability problems, but they do not alert on issue spikes. For the closed beta, define an additional error alert in the Sentry UI.

### Setup (Sentry UI)

1. Open **Alerts** → **Alert Rules** → create alert rule.
2. Filter scope: `environment=beta`.
3. Start with a simple threshold such as **more than `N` new issues in 1 hour**.
4. Add the team notification action used for beta operations.

Tune `N` after the first beta days based on normal issue volume, so noise stays manageable while true regressions still trigger quickly.

### What triggers an alert

| Condition | Alert |
|-----------|-------|
| Timeout or connection failure | uptime issue |
| HTTP **503** (`unhealthy`, for example database down) | uptime issue |
| HTTP **503** with `"status": "maintenance"` | uptime issue, when the maintenance lasts longer than the failure tolerance |
| HTTP **200** with `"status": "degraded"` | no uptime issue; the [health watch](#health-watch) opens one issue per failing check |

Sentry Uptime does not parse JSON response bodies, and the public `/health` omits the version and the details of the
checks. Use `php bin/console app:check:health`, the Admin ops dashboard, or [health-check.md](health-check.md).

Related: [health-check.md](health-check.md) (`GET /health` response format).
