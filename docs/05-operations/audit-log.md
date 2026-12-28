# Audit log

What the audit log (`audit_log`) records, who writes it, how entries belong together and who can read
them. The audit log is a record of individual events: entries are only appended, never changed
or merged by the application. It is supplementary and not an operational source (ADR 016).

Related: [audit-log-maintenance.md](audit-log-maintenance.md) (why imports suppress bulk entities),
[observability-sentry.md](observability-sentry.md), [ADR 025](../02-architecture/decisions/025-audit-log-correlation-and-timeline-grouping.md)
(correlation and grouping for the audit timeline, issue #955).

## Fields

Entity: [`AuditEntry`](../../src/Shared/Infrastructure/Audit/Entity/AuditEntry.php).

| Column | Content | Notes |
|--------|---------|-------|
| `id` | identity | the only reliable order between entries with the same timestamp |
| `occurred_at` | time of the write, from `ClockInterface` | `TIMESTAMP(0)`: seconds only, all entries of one flush share it |
| `request_id` | correlation id of the request, command run or message (see [Correlation](#correlation)) | up to 128 characters |
| `actor_id` | user who caused the change | `NULL` for anonymous, CLI and system activity, and after a hard delete of the user (`ON DELETE SET NULL`); a removed account keeps its id as the pseudonymous reference (ADR 052) |
| `origin` | `http`, `cli` or `messenger` | where the code ran, not who triggered it |
| `action` | `create`, `update`, `delete`, `export`, `download`, `impersonate`, `impersonate_exit` | |
| `entity_class` | FQCN of the affected entity, or the pseudo class `data_export` | |
| `entity_id` | id of the affected entity, or the exporter key for exports | `NULL` when the entity has no id |
| `changes` | JSON `{field: {old, new}}` | empty for `delete` and for the explicit loggers, except the failed reminder delivery, which records the change of its guarded update |
| `metadata` | JSON, see below | `NULL` when nothing applies |
| `intent` | copy of `metadata.intent` | for filtering; `NULL` without intent |
| `outcome` | `success`, `blocked` or `failed` | only where the entry states it: exports (`blocked`, `success`), the intents `import.run.failed` and `hospital.reminder_failed`, and `user.account_removed` and `hospital.data_removed` (`success` or `failed` from `intent_metadata.outcome`); otherwise `NULL` |
| `request_id_kind` | `generated` or `legacy` | `legacy` for all entries written before ADR 025, whose HTTP request id may have come from a client |
| `session_ref` | random reference of the authenticated session | `NULL` without a logged-in session and for all entries written before ADR 025 |

Indexes: `request_id`, `(entity_class, entity_id)`, `actor_id`, `(occurred_at, id)`,
`(actor_id, occurred_at, id)`, `intent`, `session_ref`.

`intent` and `outcome` are set when an entry is written ([`AuditEntry`](../../src/Shared/Infrastructure/Audit/Entity/AuditEntry.php)
`intentFrom()` / `outcomeFrom()`). Entries written before ADR 025 got them once from the stored metadata with the
same rules (v0.3-beta).

### Metadata keys

| Key | Written by | Content |
|-----|------------|---------|
| `intent` | Doctrine subscriber, download logger | name of the business action, for example `user.settings.password_changed`, `import.run.failed` |
| `intent_metadata` | Doctrine subscriber | free-form context of the intent, for example `hospital_id` or `section`; `import_id` and `reason` (an `ImportRunReasonCode`, in older runs an exception message) for `import.run.failed`; `hospital_id`, `owner_id`, `reporting_period`, `trigger`, `owner_locale` for `hospital.reminder_sent`; `hospital_id`, `reporting_period` (the reporting month, as for `hospital.reminder_sent`) and `reason` (a `NotificationDeliveryFailureReason`) for `hospital.reminder_failed`; `trigger` (`self` or `admin`), `routine_version`, `outcome`, `steps` (rows per participant and item, ending with `audit` and `account`) or `failed_step` for `user.account_removed`; `reason` (`personal_data`, `contact_details`, `third_party`, `other`) and `erased_entries` for `comment.redacted`; `routine_version`, `outcome`, `steps` (rows per participant and item) or `failed_step` for `hospital.data_removed` |
| `clientIp`, `userAgent` | all producers in HTTP requests except exports | personal data; client IP depends on `SYMFONY_TRUSTED_PROXIES`; removed after 90 days |
| `upstreamRequestId` | all producers | well-formed `X-Request-Id` the client or a proxy sent; for tracing only |
| `exporterKey`, `hospitalIds`, `filters`, `rowCount`, `blocked`, `success` | export logger | the only recorded outcome besides the `import.run.*` intents |
| `import_id` | download logger | |
| `impersonatorUserId`, `impersonatorUsername`, `targetUserId`, `targetUsername` | impersonation | |

## Producers

| Producer | Writes | When |
|----------|--------|------|
| [`AuditingDoctrineSubscriber`](../../src/Shared/Infrastructure/Audit/Doctrine/AuditingDoctrineSubscriber.php) | `create` / `update` / `delete` for entities marked `#[Audited]` | on every flush |
| [`ExportAuditLogger`](../../src/Shared/Application/Export/ExportAuditLogger.php) | `export` | each data export, also blocked ones |
| [`ImportSourceDownloadAuditLogger`](../../src/Import/Application/Service/ImportSourceDownloadAuditLogger.php) | `download` | successful download of an import source file |
| [`SwitchUserSubscriber`](../../src/User/Infrastructure/Security/SwitchUserSubscriber.php) | `impersonate`, `impersonate_exit` | an admin starts or ends impersonation |
| [`AccountRemover`](../../src/User/Infrastructure/AccountRemoval/AccountRemover.php) | `update` of the `User`, intent `user.account_removed` | an account is removed (ADR 052); also for a failed attempt, written after the rollback; a self-removal stores no IP address or user agent |
| [`HospitalDataRemover`](../../src/Allocation/Application/HospitalDataRemoval/HospitalDataRemover.php), [`HospitalDataRemovalOutcome`](../../src/Allocation/Infrastructure/HospitalDataRemoval/HospitalDataRemovalOutcome.php) | `update` of the `Hospital`, intents `hospital.data_removal_requested` (the field changes of the request) and `hospital.data_removed` (empty `changes`) | the removal of a hospital's data is requested and finished, or failed once Messenger gives up on the job (#1539, #2693, [hospital-data-removal.md](hospital-data-removal.md)) |
| [`AuditedTextRedactor`](../../src/Shared/Infrastructure/Audit/AuditedTextRedactor.php) | `update` of a `PostComment` or `DataRequestComment`, intent `comment.redacted`, empty `changes` | an administrator redacts a comment (ADR 052, section 6); the entry holds neither the removed nor the new text |
| [`MonthlyReminderFailureAuditLogger`](../../src/Engagement/Infrastructure/Audit/MonthlyReminderFailureAuditLogger.php) | `update` of the `MonthlyReminderDispatch`, intent `hospital.reminder_failed` | a monthly reminder delivery failed for good and failed its dispatch (#1173); no actor, the failure is system activity |

Rules of the Doctrine subscriber:

- Audited entities live in the Allocation, Content, Encounter, Engagement, Import, Shared and User
  contexts; search for `#[Audited]` for the current list. `MonthlyReminderDispatch` is audited so that
  sending a monthly reminder writes an entry with the intent `hospital.reminder_sent` (#1137). A failed
  delivery fails the dispatch with a guarded SQL update (only the current attempt of a queued dispatch),
  which this subscriber does not see; `MonthlyReminderFailureAuditLogger` writes its entry explicitly, and
  only when the update changed the dispatch, so a failure announced again by the reconciliation is
  recorded once (#1173).
- `createdAt`, `updatedAt`, `createdBy`, `updatedBy` and fields with `#[AuditIgnore]` are skipped.
  Fields with `#[AuditSensitive]` (the password hash) are stored as `********`.
- `create` stores a snapshot of all fields and to-one associations, `update` only changed fields,
  `delete` no fields.
- The intent comes from `AuditContext::beginIntent()` around the flush. An intent alone writes
  nothing; without an audited change there is no entry.
- Allocation imports suppress bulk entities (`ImportRunSuppressedAuditClasses`), see
  [audit-log-maintenance.md](audit-log-maintenance.md).
- The `reference` fixture group writes the synthetic reference catalog without audit entries (#2229); a real
  catalog import is audited.

Not recorded: logins, logouts, failed logins, page views and read access other than exports and
source file downloads.

## Correlation

[`AuditContext`](../../src/Shared/Infrastructure/Audit/AuditContext.php) holds the request id, origin,
actor, session reference, intent, client IP, user agent and upstream request id of the current unit
of work ([ADR 025](../02-architecture/decisions/025-audit-log-correlation-and-timeline-grouping.md)).

| Unit | Request id | Session reference | Actor |
|------|------------|-------------------|-------|
| HTTP request | always a new UUIDv7. Sent back in the `X-Request-Id` response header and set as Sentry tag `request_id`. A well-formed incoming `X-Request-Id` (`[a-zA-Z0-9._-]{1,128}`) is kept as `upstreamRequestId` and Sentry tag `upstream_request_id`. | of the logged-in session | logged-in user; during impersonation the original admin |
| Messenger message | the request id of the code that dispatched it (`RequestIdStamp`), otherwise a new UUIDv7 | of the dispatching session (`SessionRefStamp`) | the dispatching user (`ActorStamp`) |
| Console command | one UUIDv7 for the whole run | none | none unless the command sets one |

### Session reference

[`AuditSessionRefSubscriber`](../../src/Shared/Infrastructure/Audit/Http/AuditSessionRefSubscriber.php)
keeps a random UUIDv4 in the attribute `_audit_session_ref` of the server-side session. It is not the
session id, it is never sent to the browser, and knowing it gives no access.

- A login starts a new reference, unless the same user authenticates again in the same session
  (re-authentication on the login page, #2455). The reference is set when the authentication token is created
  (`AuthenticationTokenCreatedEvent`), so entries written while the login is handled, such as linking
  the cookie consent, already carry it.
- Logout ends the session and with it the reference. Impersonation keeps the admin's reference.
- A session that was logged in before the reference existed gets one on its next request.
- Anonymous visitors get none; the subscriber never starts a session.
- Logins and logouts are not audit events, so a session shows from its first audited entry on.

Consequences:

- Entries of one HTTP request share a request id, and so do the asynchronous jobs it dispatched.
  Those jobs run later (seconds to minutes) with origin `messenger`.
- A long console command (for example a backfill) writes all its entries under one request id.
- Entries with `request_id_kind = legacy` may share an HTTP request id that a client sent, so they
  are not reliable request groups.
- The explicit export and download loggers fall back to a 32-character hex id when no request id is
  set; this happens only outside HTTP and Messenger.
- Older entries have no session reference; their sessions can only be estimated from actor and time.

## Audit timeline

**Admin → System → Audit timeline** (`/admin/audit`, also a tile on the admin dashboard) shows the
audit log newest first, 100 entries per page. It replaced the EasyAdmin table at `/admin/audit-log`;
old links to that table and to its entries redirect to the timeline and to the entry's permalink.

- **Request stacks:** entries with the same request id form one expandable stack. A request id with
  `request_id_kind = legacy` is stacked only when all its entries share actor and origin; otherwise its
  entries are shown one by one. Entries of background jobs the request started are listed apart.
  Nothing is grouped by time.
- **Order:** `occurred_at DESC, id DESC`; inside a stack oldest first. Entries written in the same
  second keep the order in which they were written.
- **Page boundaries:** pages continue with the entries before the last one shown (keyset), so new
  entries never shift an open page. A stack whose request has more entries than the page shows
  "n of m entries on this page" and links to the request view, which lists up to 500 entries of the
  request and says so when there are more.
- **Filters:** the **Filter** panel above the timeline is a GET form; it opens by itself while a filter
  is active. Every filter is a query parameter, so a filtered view can be linked and paging keeps it:
  `from`, `to` (`YYYY-MM-DDTHH:MM` in Europe/Berlin, the zone `occurred_at` is stored in; from
  inclusive, to exclusive), `actor` (user id, or `none` for entries without actor), `origin`, `action`,
  `intent`, `entity` (class name), `entityId`, `request`, `session`, `outcome`. Invalid values are
  ignored. The choices for actor, intent and object type are read from the audit log itself. Active
  filters are listed above the timeline with a reset link.
- **Actor names:** the timeline shows the actor's current display name with the username as tooltip, the
  entry details "Name (@username)", the actor filter and its badge "Name (@username)", sorted by the
  visible name (#1240). Users without a display name appear by username. The log itself stores only
  `actor_id`; the names are read from the user table when the page is rendered.
- **Matching and context:** with a filter, a stack shows only the matching entries and says how many of
  the request's entries match. The request view shows all entries of the request and marks those that
  do not match as **Context**.
- **Sessions and activity periods:** filtered to one actor (`actor=<id>`), the timeline groups the
  entries into bands ([ADR 025](../02-architecture/decisions/025-audit-log-correlation-and-timeline-grouping.md)):
  - **Session:** entries with the same `session_ref`, whatever the time between them. The band links to
    all entries of that session.
  - **Inferred activity period:** entries without `session_ref` that follow each other with at most
    30 minutes in between. It is labelled *estimated* and says that it is no session evidence: separate
    sessions may fall into one period, one session may be split. It is computed for display and never
    stored.
  - Request stacks stay intact inside a band; a stack counts with its first entry's session reference.
  - A band at the top or bottom of a page says that it may continue on newer or older entries.
  - Without an actor filter, or with `actor=none`, there are no bands: entries of different actors would
    interleave, and entries without actor belong to nobody's session.
- **New entries:** on the first page, the timeline asks every 60 seconds (while the tab is visible)
  how many entries matching the filter were written after the newest one shown
  (`/admin/audit/new-count`). When there are some it shows "n new entries – show", a link that reloads
  the page; it never inserts entries into the open page. It counts up to 100 and then says "more than".
- The overview shows names of changed fields, never their values. Expanding an entry loads its
  details: links to the entry's permalink (`/admin/audit/entries/{id}`), its request, the same actor,
  the object's history, the same intent and the same session; the recorded changes (previous and new
  value per field); and the metadata. Stored values are always shown as text. JSON longer than 20,000
  characters is shortened and marked as such.
- Entries and stacks open with the keyboard (Enter or Space on the summary line). Each entry shows its
  action as text next to the icon; colour only repeats it. On narrow screens the change table turns into
  one block per field.

### Dashboard card "Recent notifications"

The admin dashboard shows the last 10 audit events that may require an admin to act, in the look of
the timeline (#1137). `RecentNotificationEvents::INTENTS` is the one list of these intents.

Rule for this list (#1165): an event belongs in the card only if an admin may have to *do* something
because of it, for example check a failed import or give a new user access. Everything that is only
worth reviewing stays in the audit timeline and out of the card, such as role changes or disabled
users by an admin, exports, access grants given by hospital owners, password resets or encounter key
changes. Notices that have their own place on the dashboard or in the menu (failed messages, storage,
feedback in quarantine) are not repeated.

| Intent | Label | Context |
|---|---|---|
| `import.run.failed` | Import failed | import name, hospital, translated reason code; free-text reasons of older runs only in the log |
| `user.registered` | New registration | username |
| `hospital.reminder_failed` | Reminder not delivered | hospital, reporting month, translated delivery failure reason |

Sent reminders (`hospital.reminder_sent`) need no action and stay in the audit timeline only (#1173).

Checked again for the dashboard rework (#1322), no intent added: failed encounter imports run through
`ImportRunLifecycle` and already appear as `import.run.failed`; failed scheduled job runs are not audited and
show in the health banner and on the job runs page; feedback in quarantine has its own menu entry.

Each request and intent counts once. Every event links to its request (`/admin/audit/requests/{requestId}`);
"Show all in the audit log" opens the unfiltered timeline. Records that no longer exist are shown by id.

## Access and sensitive data

- Only `ROLE_ADMIN` can read the audit log, through the audit timeline (`AuditTimelineController`) and
  its endpoints: entry details, request view, new-entries count. There is no other read access.
- `clientIp`, `userAgent`, usernames, display names and the export filters are personal data. A change of
  the optional `User::$displayName` is recorded as an `update` of the user (intent
  `user.settings.profile_updated` when the user saves it in the account settings). Exception messages in
  `intent_metadata.reason` may contain technical details.
- Session cookies, session ids and authentication tokens are not stored.
- Entries are not deleted automatically. IP address and user agent (`metadata.clientIp`, `metadata.userAgent`) are
  removed from every entry older than 90 days by the daily job `audit_connection_data_retention` (04:35, #1573,
  decision D10); action, entity, time, actor, outcome and field changes stay. When an account is removed (ADR 052), its entries stay, but the personal
  values leave them: IP address and user agent of the entries it caused, `username`, `email`, `pendingEmail`,
  `displayName` and `locale` in the `changes` of the entries about it, its username in impersonation metadata, the consent values of its
  cookie consents and the copied address in reminder dispatches. The removal suppresses the field-level audit of its
  own writes, so the old values are not stored again ([AuditPersonalValueEraser](../../src/Shared/Infrastructure/Audit/AuditPersonalValueEraser.php)).
- When an administrator redacts a blog or research comment (ADR 052, section 6), the text field (`content` or `body`)
  is set to `null` in every earlier entry of that comment, including the one that created it; the change itself is
  written with the field-level audit suppressed, and one `comment.redacted` entry records actor, time and reason
  category instead.
- When a hospital's data is removed (#1539, ADR 052 section 9), the entries about every audited row deleted with it
  keep action, entity, time, actor and outcome, but their `changes` are emptied (the list is in
  [hospital-data-removal.md](hospital-data-removal.md#what-is-removed)).

## Known gaps

1. Request groups can contain asynchronous jobs far away in time.
2. `occurred_at` has second precision; the order inside a second is given only by `id`.
3. Entries written before ADR 025 have no session reference and may have a client-sent request id.
4. An outcome is recorded only for exports, failed import runs and failed reminder deliveries.
