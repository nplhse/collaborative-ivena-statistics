# Content Security Policy

Related: [observability-sentry.md](observability-sentry.md) (Sentry SDK), [deployment.md](deployment.md) (pre-deploy checks)

Production sends an enforced **Content-Security-Policy** via [NelmioSecurityBundle](https://symfony.com/bundles/NelmioSecurityBundle) since v0.4.5-beta (#580): the browser **blocks** what the policy does not allow and reports the violation. Until then it was report-only (since v0.1-beta, #270).

## When CSP is active

| Environment | CSP header | Sentry reporting |
|-------------|------------|------------------|
| `dev` / `test` | No | No |
| `prod`, `SENTRY_DSN` empty | Yes (`Content-Security-Policy`) | DevTools only |
| `prod`, `SENTRY_DSN` set | Yes, includes `report-uri /monitoring/csp-report` | Browser POSTs to the application, which forwards to Sentry **Issues** (#974) |

## Configuration

| Piece | Location |
|-------|----------|
| Policy directives | [`config/packages/nelmio_security.yaml`](../../config/packages/nelmio_security.yaml) (`when@prod` → `csp.enforce`) |
| `report-uri` | Same file, `report-uri: ['%env(csp_report_uri:SENTRY_DSN)%']`: [`CspReportUriEnvVarProcessor`](../../src/Shared/Infrastructure/Monitoring/Tunnel/CspReportUriEnvVarProcessor.php) returns the application's endpoint `/monitoring/csp-report` while `SENTRY_DSN` is set and nothing otherwise, so Nelmio leaves the directive out |
| Report endpoint | [`SentryTunnelController`](../../src/Shared/UI/Http/Controller/SentryTunnelController.php) and [`SentryTunnel`](../../src/Shared/Infrastructure/Monitoring/Tunnel/SentryTunnel.php), see [observability-sentry.md](observability-sentry.md#browser-tunnel-and-csp-reports) |

Clickjacking protection (`X-Frame-Options: DENY`) stays in the same Nelmio file and is independent of CSP.

### Reports through the application (#974)

Browsers send their reports to the application, never to Sentry directly. The endpoint accepts
`application/csp-report` (and `application/json`) up to 32 KiB, at most 20 reports per IP address in 10 minutes
(keyed hash, not stored), removes query strings and fragments from the URLs, drops the script sample and unknown
fields, and forwards the report to Sentry's security endpoint of the project in `SENTRY_DSN`, tagged with environment
and release. Sentry sees the server's address, not the visitor's. `SENTRY_CSP_REPORT_URI` is no longer read.

## Current policy (enforced)

| Directive | Value | Notes |
|-----------|-------|-------|
| `default-src` | `'self'` | Baseline |
| `base-uri` | `'self'` | |
| `object-src` | `'none'` | |
| `script-src` | `'self'`, `'unsafe-inline'`, `data:` | Legacy inline scripts; AssetMapper CSS importmap (`data:application/javascript,`); `es-module-shims` is self-hosted (do not allow `ga.jspm.io`) |
| `style-src` | `'self'`, `'unsafe-inline'` | Twig `style=""`, inline `<style>` |
| `style-src-attr` | `'unsafe-inline'` | Inline `style=""` attributes, an accepted exception ([ADR 047](../02-architecture/decisions/047-inline-style-attributes-allowed-by-csp.md)). Appended by `StyleAttributePolicyListener`, because Nelmio 3.9 does not know the directive |
| `img-src` | `'self'`, `data:`, `https://*.tile.openstreetmap.org` | Favicon, Leaflet |
| `font-src` | `'self'`, `data:` | |
| `connect-src` | `'self'`, `https://*.tile.openstreetmap.org` | Fetch/XHR and OSM tiles; Sentry is reached through the application only (#974) |
| `form-action` | `'self'` | |
| `frame-ancestors` | `'none'` | No embedding in frames of other sites (#580) |

`frame-ancestors 'none'` forbids embedding the application in frames of other sites; `X-Frame-Options: DENY` stays as the fallback for older browsers.

## Verification

### Response header

```bash
curl -sI https://<APP_URL>/login | grep -i content-security-policy
```

Expect `Content-Security-Policy` with `default-src 'self'` and `frame-ancestors 'none'`, and no `Content-Security-Policy-Report-Only`. When `SENTRY_DSN` is set, the header should also contain `report-uri /monitoring/csp-report`.

Use a page that answers without a sign-in, such as `/login`. Pages behind the sign-in (for example `/statistics/`) answer with a redirect to `/login`, and the redirect carries no policy header, so `grep` prints nothing.

### Manual violation (browser console)

On any prod page, open DevTools → **Console** and run:

```javascript
const s = document.createElement('script');
s.src = 'https://cdn.jsdelivr.net/npm/lodash@4/lodash.min.js';
document.body.appendChild(s);
```

Expect `Refused to load …`: the script is blocked, the rest of the page keeps working.

With Sentry configured, check **Issues** (not Logs) within a few minutes. In **Network**, look for a POST to `/monitoring/csp-report` (answered with Sentry's status, usually `201`).

### Automated test

- [`bin/check-prod-csp`](../../bin/check-prod-csp) checks the prod header, with `SENTRY_DSN` empty and set (report-uri of the application, no Sentry host in the header). CI runs it in the **Prod kernel smoke** job; locally: `APP_ENV=prod APP_DEBUG=0 php bin/check-prod-csp`.
- [`tests/Shared/Functional/Security/ContentSecurityPolicyTest.php`](../../tests/Shared/Functional/Security/ContentSecurityPolicyTest.php) asserts that the test environment sends no CSP header and smoke-loads `/explore/allocation` and `/statistics/`.

## Sentry integration

CSP violations are **not** PHP exceptions. They appear under **Issues**, often titled with the violated directive and `blocked_uri` (for example `script-src-elem` / `cdn.jsdelivr.net`).

| Channel | CSP violations? |
|---------|-------------------|
| **Issues** | Yes |
| **Logs** | No (unless you log them yourself) |
| **Performance** | No |

The browser sends reports only when `SENTRY_DSN` is set (adds `report-uri /monitoring/csp-report` to the header). They
count against the error quota of Sentry; the rate limit per IP address keeps a single browser from using it up.

See [observability-sentry.md](observability-sentry.md) for general Sentry setup (`SENTRY_DSN`, environment, traces).

## Browser console messages

| Message | Cause | Action |
|---------|-------|--------|
| `does not specify a report-to` | Only `report-uri` is used | Ignore (reports still arrive) |
| Report not in Sentry | `SENTRY_DSN` empty, rate limit (429), or Sentry unreachable (503, logged as `sentry.tunnel.forward_failed` at info level) | Check the response of `POST /monitoring/csp-report` in **Network** |
| `Refused to load …` / `Refused to execute …` | Blocked by the policy | Check whether the page still works; see triage below |

## Triage checklist (beta)

A CSP issue is **not** automatically a security incident. Classify before escalating.

### Quick decision

```
New CSP issue in Sentry
        │
        ▼
Known test / deploy / single event from you?
   YES → Resolve, add note ("manual test", etc.)
   NO
        ▼
blocked_uri known and expected in your stack?
   YES → Policy backlog (P2) or false positive
   NO
        ▼
Multiple users / many events / unknown domain?
   YES → Investigate (see Escalate)
   NO → Watch 24–48h
```

### Ignore / low priority

| Pattern | Example | Why |
|---------|---------|-----|
| Your own test | `cdn.jsdelivr.net`, `example.com` | Manual console test |
| Browser extension | `chrome-extension://`, `moz-extension://` | Not your application |
| Single event, single user, you were testing | lodash script test | Reproducible |
| Import-map polyfill in ancient UAs | `blocked_uri: blob:` with source `es-module-shims` | Chrome without import maps (for example Chrome 79) creates blob workers; the polyfill is self-hosted. Do not add `blob:` to `script-src`. |

**Action:** Resolve the issue; comment with the reason.

### EasyAdmin and nonces

EasyAdmin calls Nelmio’s `csp_nonce()` and adds `'nonce-…'` to `script-src` / `style-src` on `/admin` responses. Under **CSP Level 3**, that **disables `'unsafe-inline'`** for those directives — even though the YAML policy still lists it. Inline event handlers (`onsubmit`), bare `<script>` / `style=""` attributes, and vendor-injected `<style>` without a matching nonce therefore are blocked and reported on admin pages only.

Style attributes are not affected: `style-src-attr 'unsafe-inline'` allows them on every page, also with a nonce in `style-src` ([ADR 047](../02-architecture/decisions/047-inline-style-attributes-allowed-by-csp.md)). Before it was added (#580), they caused nearly all reports (`style-src-attr`, `blocked_uri: inline`).

Mitigations already in place for the known Failed Messages / dashboard KPI noise:

- Confirm dialogs and select-all → Stimulus (`confirm-submit`, `checkbox-select-all`)
- Inline layout styles → CSS classes in `admin-kpi.css`
- ApexCharts injected styles → `chart.nonce` from `<meta name="csp-nonce">` via `applyChartNonce()` in `assets/lib/load-apexcharts.js`

Further admin surfaces (media, import reject, feedback context, audit timeline):

- Media snippet copy → Stimulus (`copy-to-clipboard`)
- Media upload filename preview → Stimulus (`file-input-preview`) instead of EasyAdmin `onchange`
- Import Reject / Feedback JSON → `<pre class="ea-json-pre">` (no CodeMirror `CodeEditorField`)
- Audit timeline: details load through the Stimulus controller `timeline-details`, the new-entries notice through `audit-new-entries`; JSON max-height and layout are CSS classes in `admin-kpi.css` (`.timeline-*`, `.ea-audit-*`)

Resolve matching Sentry CSP issues as `policy-gap` after deploy if they stop recurring.

### Policy gap (fix later, not an attack)

| Pattern | Example | Action |
|---------|---------|--------|
| Known CDN you plan to allow | New analytics or font host | Add to CSP in P2 or refactor to `'self'` |
| Same route after a feature deploy | New external asset on one page | Extend policy or self-host |
| OpenStreetMap variant | Unexpected tile subdomain | Adjust `img-src` / `connect-src` if legitimate |
| Other tile host | `MAP_TILE_URL` points to another provider | Add that host to `img-src` / `connect-src` |
| EasyAdmin + nonce (see above) | `script-src-attr` / `style-src-elem` on `/admin/…` with `blocked_uri: inline` | Prefer Stimulus / CSS / vendor nonce; do not “fix” by removing EasyAdmin nonces |

**Action:** Open a P2 ticket; resolve the issue if it is understood backlog.

### Watch (24–48 hours)

| Pattern | Example |
|---------|---------|
| Few events, few users | Same `blocked_uri` on one route |
| Admin-only routes | `/admin/…` after a template change |

**Action:** Leave open briefly; resolve if it does not repeat.

### Escalate (security concern)

| Pattern | Example | Why |
|---------|---------|-----|
| Unknown domain | Random TLDs, raw IPs | Not in your stack |
| `javascript:` or suspicious `data:` in `blocked_uri` | Injection vectors | |
| Many users or rapid spike | 50+ events in minutes | Possible active abuse |
| Suspicious `document_uri` | Query string with `%3Cscript%3E`, encoded payloads | Reflected XSS attempt |
| Unknown script on core routes | `/login`, `/import`, `/explore` | Targeted |

**Action:** Do not resolve immediately. Capture `document_uri`, `blocked_uri`, time, and user (if visible). Check whether the URI appears in templates, user content, or logs. Treat as a security review if the pattern persists.

### Report fields

| Field | Question |
|-------|----------|
| `document_uri` | Which page/route? Suspicious query? |
| `blocked_uri` | What was loaded? Known CDN or unknown? |
| `violated_directive` | `script-src-elem` = external script; `connect-src` = fetch; `img-src` = image |
| `original_policy` | Matches deployed config? |
| Event count | One-off vs wave? |

### Known-good sources (this project)

These should align with the current policy:

- Scripts/styles: `'self'`, `'unsafe-inline'`, `data:` (AssetMapper)
- Images: `'self'`, `data:`, `*.tile.openstreetmap.org`
- Connect: `'self'`, OSM tiles (Sentry is reached through the application only, #974)
- Import-map polyfill: `es-module-shims` from `'self'` via [`importmap.php`](../../importmap.php). AssetMapper falls back to `https://ga.jspm.io/…` only when that package is missing — a `ga.jspm.io` report after deploy is a regression, not a CDN to allow.

Reports outside these patterns on your own pages deserve a closer look.

### Sentry workflow (beta)

| Step | Recommendation |
|------|----------------|
| New CSP issue | Label `csp` or `security` if you use labels |
| After triage | `test`, `extension`, `policy-gap`, or `investigate` |
| Manual tests | Resolve with note |
| Real suspicion | Assign owner |

> **CSP issue ≠ hack.** Clarify the source first: test, extension, policy gap, or genuine concern. Escalate mainly on unknown `blocked_uri`, many users/events, or suspicious URLs.

## Audit (SEC-014)

Pre-beta security review **accepted** Report-Only CSP with `'unsafe-inline'` for the beta period. v0.4.5-beta switched it to `enforce` (#580) after the reports since v0.4-beta had been triaged.

**Exit criteria for switching Nelmio to `enforce`** (met for v0.4.5-beta):

1. `SENTRY_DSN` is set in production and reports reach Sentry Issues reliably through `/monitoring/csp-report` (#974).
2. A steady triage rhythm exists (see checklist above); unexpected issues are classified within a few days.
3. Violation noise is low: few recurring unknown `blocked_uri`s on core routes after triage.
4. Then: switch Nelmio to `csp.enforce` with the same `report-uri`, so violations are still reported — see P2 roadmap below.

## Inline scripts (#580)

The application has no inline event handlers and no `javascript:` URLs; use Stimulus instead (`click-proxy` to click another element, `confirm-submit` for confirm dialogs, `autosubmit` to submit a form on change). The few inline `<script>` elements carry a nonce: `<script nonce="{{ csp_nonce('script') }}">`, and `importmap()` gets one with `importmap('app', {nonce: csp_nonce('script')})`. Once a page asks for a nonce, Nelmio adds it to `script-src`, and browsers with CSP Level 2 or later ignore `'unsafe-inline'` for scripts on that page; it stays in the policy only as a fallback for older browsers. JSON data blocks (`<script type="application/json">`) are not executed and need no nonce. The downloaded data preparation tool is a standalone file with its own `<meta>` policy and keeps its plain inline scripts.

## P2 roadmap (enforce)

The policy is enforced since v0.4.5-beta (#580); the remaining items tighten it further:

- Remove `'unsafe-inline'` where possible (nonces, Stimulus, extracted CSS)
- ~~Inline event handlers (`onclick`, `onsubmit`) → Stimulus~~ done (#580)
- AssetMapper: consider `strict-dynamic` + nonces instead of `data:` in `script-src`
- ~~Add `enforce` block in Nelmio~~ done (#580); one enforced policy with `report-uri`, no second report-only policy
- ~~Re-add `frame-ancestors 'none'` under enforce (with `X-Frame-Options` as fallback)~~ done (#580)

## Further reading

- [deployment.md](deployment.md#pre-deploy-verification) — pre-deploy CSP header check
- [configuration.md](../06-reference/configuration.md) — `SENTRY_DSN`
- [observability-sentry.md](observability-sentry.md) — errors, logs, traces, uptime
