# Notifications

Personal notifications for users: a persistent in-app inbox, toasts for active sessions and email. The architecture is decided in [ADR 016](../../02-architecture/decisions/016-notification-system.md); this page describes what exists today and how to use it.

## Status

| Part | State |
|------|-------|
| Definitions, registry, validation | available |
| Publisher with deduplication and recipient state | available |
| Channel resolution (defaults, mandatory channels, overrides) | available |
| In-app UI (bell, dropdown, overview, read/remove) | available |
| Retention and daily recount | available |
| Toasts and polling | available |
| Import notifications incl. batch summary | available |
| Email delivery | available |
| Preferences (storage and settings page) | available |
| Monthly reminder and its opt-out | available |
| Admin notifications | available |

## Notification types

| Type | Category | Default channels | Recipients | Published when |
|------|----------|------------------|------------|----------------|
| `content.reaction_received` | Community | in-app (only channel) | author or owner of the content | others reacted to a post, comment or activity; one grouped entry per target ([details](../content/reactions.md#notifications)) |
| `import.completed` | Imports | in-app, toast | upload: creator and hospital owner; reprocess or console run: its initiator; batch and bulk reprocess runs: nobody (see `import.batch_finished`) | an import run ends as completed or partial |
| `import.failed` | Imports | in-app, toast | as above | an import run ends as failed (text from the reason code) |
| `import.batch_finished` | Imports | in-app, toast | the user who started the batch (`--notify-user=<user id>` or bulk reprocess) | the last item of a batch finished and none failed ([details](../import/batch-requeue.md#completion-and-summary)) |
| `import.batch_failed` | Imports | in-app, toast (high priority) | as above | the last item of a batch finished and at least one failed |
| `import.bulk_deleted` | Imports | in-app, toast | the user who started a bulk deletion on the import list | the background deletion finished without failures ([details](../import/bulk-actions.md#delete-selected-imports)) |
| `import.bulk_delete_failed` | Imports | in-app, toast (high priority) | as above | the background deletion finished and at least one import could not be deleted |
| `user.first_import` | Imports | in-app, toast | the import's creator (hospital-scoped; not announced when the import is gone) | the creator's first successful import is recorded |
| `engagement.monthly_reminder` | Reports | email (web optional) | the hospital owner | the reminder is due by the hospital's import rhythm (first working day of the month after the period), an administrator sends it by hand, or it is sent from the CLI |
| `announcement.new_feature` | Announcements | web | every enabled user | a new feature is introduced (parameter `feature`); the notification system itself was announced by a migration at deploy time |
| `announcement.post` | Announcements | web, toast, email (all on by default, configurable) | every enabled user | an administrator sends a published blog post as an announcement, once per post ([details](../content/blog-pinned-and-announcements.md)) |
| `hospital_assignment.decided` | Account | in-app, email | the requester | an administrator approves or rejects their hospital assignment request |
| `hospital_assignment.ownership_transferred` | Account | in-app, email | the previous owner | an approved request transfers the ownership of their hospital; says whether they keep full access |
| `hospital_data_removal.finished` | Account | in-app, email | the user who started the removal of a hospital's data | the removal finished or failed; links the page with its steps ([details](../../05-operations/hospital-data-removal.md)) |
| `participation.activated` | Account | in-app, toast, email (mandatory: the welcome mail) | the activated user | an administrator activates participation |
| `security.two_factor_reset` | Account | in-app, email (mandatory) | the user | an administrator or an operator resets two-factor authentication (#1357) |
| `security.account_locked` | Account | in-app, email (mandatory) | the user | password sign-ins to their account are locked after 20 wrong passwords within an hour (#1762); the text names the login link when the account uses it (#2506) |
| `research.request_submitted` | Data extract requests | none (opt-in: in-app, email, toast) | Board members (role-scoped, not the applicant, not excluded) | a request is submitted for the formal check ([details](../research/README.md#notifications)) |
| `research.board_vote` | Data extract requests | in-app, email | eligible Board members (role-scoped) | `kind`: `opened` (a round opens), `revision` (to members whose approval was carried over), `reminder` (48 hours before the end, to those who have not voted) |
| `research.board_status` | Data extract requests | in-app, email | Board members (role-scoped) | `kind`: `vetoed` (not to the member who vetoed), `withdrawn` |
| `research.commented` | Data extract requests | in-app | Board members and admins who voted or commented; the applicant for comments of others they may read | a new comment (`own`: 1 for the applicant) |
| `research.decided` | Data extract requests | in-app, email | the applicant | `outcome`: returned, revision requested, approved, rejected, stopped or expired |
| `research.export` | Data extract requests | in-app, email | the recipient | `kind`: `released`, `release_expiring` (14 days before, without an export), `provided`, `download_expiring` (24 hours before) |
| `research.admin` | Data extract requests | in-app, email | all admins (role-scoped) | `kind`: `approved` (prepare queries and release), `vetoed` (admins who are not Board members), `failed`, `blocked` |
| `admin.user_registered` | Administration | in-app, email | all admins (each chooses in the settings) | a user registers |
| `admin.login_failure_pattern` | Administration | in-app, email | all admins (each chooses in the settings) | the daily job flags a day with suspicious failed sign-ins (#1487, [authentication.md](../user/authentication.md#failed-sign-in-counters)) |
| `admin.import_failed` | Administration | in-app, email | all admins (each chooses in the settings) | an import run ends as failed (text from the reason code) |
| `admin.feedback_received` | Administration | in-app, email | all admins (each chooses in the settings) | someone sends feedback that is not quarantined ([feedback](../feedback/README.md#submission-flow)) |
| `admin.feedback_quarantine_summary` | Administration | none (opt-in: in-app, email) | admins who switched it on; the migration switched it on for the admins at deploy time | the weekly job found feedback quarantined since the last summary (count only, [details](../feedback/README.md#weekly-summary)) |
| `admin.encounter_key_changed` | Administration | in-app, email | all admins (each chooses in the settings) | a hospital owner or an administrator changes the encounter pseudonym key ([details](../encounter/README.md#key-change)) |
| `admin.hospital_assignment_requested` | Administration | in-app, email | all admins (each chooses in the settings) | a participant requests a hospital assignment; links to the review page ([details](../allocation/hospital-assignment-requests.md)) |
| `admin.media_integrity_problem` | Administration | in-app, email (high priority) | all admins (each chooses in the settings) | the daily media integrity check finds missing or damaged media files (counts only; once per set of affected files, [details](../content/media-storage.md#integrity-check)) |
| `storage.capacity_alert` | Administration | in-app, email (high priority) | all admins (each chooses in the settings) | the storage capacity level rises or falls compared with the level last notified ([details](../storage/README.md#notifications)) |
| `storage.daily_report` | Administration | none (opt-in: in-app, email) | admins who switched it on | a storage measurement is stored and announced ([details](../storage/README.md#notifications)) |

Import types are hospital-scoped (redacted after access is revoked) and link to the import. One run yields at most one import notification (deduplication key `import.run_finished:{runId}`); superseded runs and runs from messages queued before import runs existed yield none.

Admin types are role-scoped (`requiredRole: ROLE_ADMIN`, hidden after the role is revoked) and configurable; email is a default, not mandatory. Recipients come from `AdminNotificationRecipientResolverInterface` (User): all enabled, verified users with `ROLE_ADMIN`; each admin chooses on the settings page which admin types to receive and on which channels (the former opt-in roles were migrated to switched-off types and removed). Each admin gets their own entry, once per user (`admin.user_registered:{userId}`), run (`admin.import_failed:{runId}`, only runs that ended as failed) feedback entry (`admin.feedback_received:{feedbackId}`) key generation (`admin.encounter_key_changed:{hospitalId}:{generation}`) set of affected media files (`admin.media_integrity_problem:{sha256 of the files}`) or flagged day (`admin.login_failure_pattern:{Y-m-d}`). The notification stores only ids, the username, import and hospital names, counts and the reason code. The failed-import email is the generic one with its own texts; the user-registered and feedback emails use customizers in the owning contexts, which load the user or feedback entry at delivery time and render their own template on the shared layout, so the signed grant link and the feedback preview (`FeedbackMailPreview`, links removed) are never stored. Email addresses, user agent, page query and context of a feedback stay in the admin area. Admin types are not reconciled: a crash between the business commit and publishing loses the notification (ADR 016).

The first-import milestone is stored in `user_import_milestone` (Import context) in the same transaction as the run's end and is never recorded twice. The migration marks users who already had a successful import, so existing users are not congratulated after the deploy.

### Monthly reminder

`Engagement` still decides when a reminder is due, keeps one `monthly_reminder_dispatch` row per hospital, upload period and trigger, and the 5-minute guard for manual sends. The reminder itself is published as a notification to the hospital owner; its email is rendered with the reminder design by `MonthlyReminderEmailCustomizer` when it is delivered (for the reference date stored with the notification). The notification's parameters name the dispatch, its hospital and the send attempt. `MonthlyReminderDeliveryStatusSubscriber` completes the dispatch from the delivery's outcome: `NotificationDeliverySent` marks it as sent, `NotificationDeliveryFailed` (also before the mailer: owner disabled, delivery job out of retries) as failed, so a failed dispatch does not block the next scheduled attempt. Every send attempt stores a new `attempt_id` on the dispatch and in the notification parameters; an outcome only changes the dispatch while it is still queued for exactly that attempt, so a late outcome of an earlier attempt never changes a newer one (ADR 019). The failure that changes the dispatch also writes an audit entry with the intent `hospital.reminder_failed`, shown in the admin dashboard card "Recent notifications" ([audit-log.md](../../05-operations/audit-log.md), #1173). The in-app entry asks for the upload month, like the email (its parameter `period`, #2137), and links to the upload page.

**Period by import rhythm** (#2101, [ADR 051](../../02-architecture/decisions/051-chosen-submission-rhythm.md),
`ReminderPeriodResolver`): the daily job runs on the first working day of every month (`MonthlyReminderDispatchGuard`)
and reminds each participating hospital whose rhythm ends a period in the month before. The reminder asks for that
*upload period*; its figures describe the *reporting period* before it.

| Rhythm | Due on the first working day of | Upload period (dispatch `reporting_period`) | Reporting period (audit `reporting_period`) |
|---|---|---|---|
| not chosen, monthly | every month | previous month, `2026-11` | month before, `2026-10` |
| quarterly | January, April, July, October | previous quarter, `2026-Q3` | quarter before, `2026-Q2` |
| yearly | January | previous year, `2026` | year before, `2025` |

**Content per period** (`MonthlyReminderContentBuilder`, `ReminderPeriodSeries`, R5 of #2101): the email keeps its
sections and swaps the period unit; the texts select their wording by `unit` (`month`, `quarter`, `year`).

| Section | Monthly (also without a chosen rhythm) | Quarterly | Yearly |
|---|---|---|---|
| Key figures, clinical profile, forced allocations, insights | reporting month | reporting quarter | reporting year |
| Comparison | previous month (and same month a year earlier) | previous quarter (and same quarter a year earlier) | previous year |
| Trend chart | 12 months up to the upload month | 8 quarters up to the upload quarter | the 12 months of the reporting year, none marked |
| Import history | 12 month tiles up to the upload month | 4 quarter tiles up to the upload quarter | 3 year tiles up to the upload year |
| Report link | monthly report | statistics dashboard for the quarter | statistics dashboard for the year |

Allocation counts are read per month and summed per quarter or year; a quarter or year tile of the import history is
green when any of its months had a successful import (by upload time, as the month tiles), amber when it only had a
failed one. The last import is shown as stale after the rhythm's late deadline (`app.import.cycle.rhythms`: 90, 182
or 545 days). Texts speak of the data import ("Erinnerung an Datenimport"); the type key
`engagement.monthly_reminder` stays. Notifications stored before #2101 got `periodUnit: month` by migration, so
their in-app text still renders.

A hospital without data of its own gets the platform figures instead (allocations and imports of the reporting period,
active hospitals). "Active hospitals" is today's count with the definition of the admin dashboard card
([kpi-aggregation.md](../kpi/kpi-aggregation.md#admin-kpi-row), `ActiveHospitalCounter`, #2111 K3): participating
hospitals whose upload cycle is on track or delayed, plus participating hospitals without a cycle assessment that had a
successful import in the last 30 days. Before #2111 it counted every hospital with a successful import in the last 30
days, participating or not.

Hospitals whose rhythm is not due count as skipped with the job run metric `skipped_not_due_for_rhythm`. Manual and
CLI sends ask for the last completed period of the hospital's rhythm on any day. The notification parameters carry
the first day of the upload period (`period`) and its unit (`periodUnit`: `month`, `quarter`, `year`).

- Owners switch the scheduled reminder off or add the in-app entry on the settings page. The former user flag `receives_monthly_submission_reminder = false` was migrated to an email override; the column is no longer read and will be dropped in a later release. An owner who keeps only the in-app entry gets no email; the dispatch is marked as sent at once.
- Deduplication: `engagement.monthly_reminder:{hospitalId}:{uploadPeriod}` for scheduled reminders (`2026-11`, `2026-Q3` or `2026`), with a `:retry:{time}` suffix when a failed dispatch is retried; CLI sends (`app:reminder:send --apply`) are always new. Manual reminders use `engagement.monthly_reminder:{hospitalId}:manual:{requestId}`: every rendered admin action carries a new request id, so a repeated submission of the same action sends nothing new.
- Manual reminders follow the owner's settings like scheduled ones: an owner who switched the email off gets only the web entry; an owner who switched the reminder off completely gets nothing, and the admin sees "opted out". There is no separate type and no way to bypass the owner's choice (also not from `app:reminder:send`).
- The former own delay between bulk emails (`MAILER_BULK_DELAY_MS`) is gone; the rate limiter of `async_mail` spaces emails.

## Email delivery

When a type resolves the email channel for a recipient, the publisher stores one row in `notification_delivery` (`pending`) and dispatches `DeliverNotificationMessage` (`async_priority_low`) in the same transaction. Types that resolve only email get an instance outside the inbox (`in_app_visible = false`) and do not touch the badge.

- `DeliverNotificationMessageHandler` locks the delivery (`SELECT … FOR UPDATE`), stops unless it is still `pending`, builds the email and hands it to Symfony Notifier with exactly the email channel. Notifier stores a `SendEmailMessage` on `async_mail`; the delivery becomes `queued` in the same transaction.
- `NotificationDeliveryStatusSubscriber` sets `sent` when the mail transport accepted the email and `failed` when the email (`transport_failed`) or the delivery job (`delivery_job_failed`) is given up. Recipients without a usable address or with a disabled account fail with `recipient_unavailable`. Failed deliveries are never restarted; they never change the business result. A final failure dispatches `NotificationDeliveryFailed` (type, parameters, reason code) for the producer, in the same transaction as the status change: if the producer cannot record it, the delivery job rolls back and is retried. An accepted email dispatches `NotificationDeliverySent` (type, parameters) after the status change; a producer error there is only logged (`notification.delivery.sent_announcement_failed`), because failing the mail job would send the email again. The hourly reconciliation announces sent and failed deliveries of its range again (`DeliveryOutcomeReconciler`), without sending anything, so producers catch up after either case; they handle both events idempotently.
- **Access at publication:** an email is only planned when the recipient may see the content now (hospital access, required role, as in the inbox). Otherwise only the inbox entry is stored and shown redacted or hidden. Emails planned earlier are not cancelled by a later revocation.
- The email is built by `NotificationEmailFactory` in the recipient's locale: by default the generic `@Notification/email/notification.html.twig` with title, message and an absolute link to the entry. A context can give a type its own mail with a `NotificationEmailCustomizerInterface` (e.g. the participation welcome mail in User). The header `X-Notification-Delivery-Id` connects the mail events with the delivery.
- **Layout and footer (#1991):** every email template extends `@Shared/email/_layout.html.twig` (header with the app name and a link to the site, one white box, footer) and uses the macros of `@Shared/email/_macros.html.twig` for the main button and the visible fallback link. After the customizers, the factory adds `greetingName` (the recipient's username, unless the customizer set its own) and `emailFooter`, so a customizer that replaces the context cannot drop them. The footer says why the recipient gets the email: for a type they can switch off "This is an automatic notification from {app} because "{label}" is switched on in your settings." with one link, *Manage this notification*, to `/settings/notifications?type=<type>#notification-type-<type>` ([Preferences](#preferences)); for a type whose email is mandatory or that is not configurable "… about your account." without a link. Role-scoped admin types get the same footer as other configurable types. A type that is no longer declared (a delivery still pending after a release removed it) gets a neutral footer without link. The footer texts come from `NotificationEmailFooter` (port `NotificationEmailFooterInterface`); `app:reminder:send` uses it as well, so its output has the footer of the delivered email (#2277).
- **Building blocks of the generic email:** a type fills them without code through optional translation keys next to `{type}.title` and `{type}.message`, in the domain of its definition: `{type}.email.heading` (shorter than the title, which stays the subject), `.email.message` (the text of the email, instead of the inbox message; in German it continues the greeting in lower case), `.email.highlight_label` and `.email.highlight` (the one fact the email is about, in a box), `.email.note` (where to go next) and `.email.action` (the button text, named after the page it opens, instead of *Open*). Missing keys fall back to title, inbox message and *Open*. The tone comes from `AppNotification::emailTone(array $parameters)` on the type class (`success`, `info`, `warning`, `danger`: a colored stripe on the box and a symbol above the heading; the symbol is a text character in a colored circle, so it shows when images are blocked; default: none). A customizer can still set the same context keys (`emailTone`, `heading`, `message`, `highlight`, `note`, `actionLabel`) when it needs data loaded at delivery time. Example: the hospital assignment types in Allocation.
- **Email rules:** one main button per email; the subject is the title, without the app name (the sender name carries it) and without a trailing period; greeting "Hello {name}," / "Guten Tag {name}," ("Hello," without a name); German texts use the formal "Sie" and the gender colon; EN and DE are added together. Layout texts live in the `shared` domain (`email.*`), footer texts of notifications in `notification` (`notification.email.footer.*`). Inline styles only, because email clients drop most of `<style>`.
- Publishing the same deduplication key again creates nothing new but dispatches deliveries of that instance that are still `pending` after 5 minutes. The hourly job (and `app:notification:reconcile`) dispatches deliveries that are still `pending` after 15 minutes again, whatever their age and independent of the reconciliation range: oldest first, at most 500 per run.
- Local: in `dev`, `DeliverNotificationMessage` and `SendEmailMessage` run synchronously in the request that publishes the notification, so emails reach Mailpit without a worker. Start the app with the Symfony CLI (`symfony serve`, `symfony console`), which provides `MAILER_DSN` for Mailpit; plain `bin/console` uses `null://null` from `.env`. In production both stay asynchronous.

## Recovery

Notifications are published after the business transaction commits. If the process dies in between, the hourly job `ReconcileNotificationsMessage` (minute 17) re-publishes the outcomes of the last 24 hours from durable records; deduplication skips those that were delivered. Producers take part through `NotificationReconcilerInterface` (Import: finished `import_run` rows, recorded milestones and finished batches; backfilled milestones without a run are never announced; batches that were closed but never completed are completed).

After a longer outage, reconcile a chosen range by hand. It may not reach further back than the shortest deduplication period (7 days by default):

```bash
php bin/console app:notification:reconcile --from="2026-10-20 08:00" --to="2026-10-21 08:00"          # checks the range only
php bin/console app:notification:reconcile --from="2026-10-20 08:00" --to="2026-10-21 08:00" --apply
```

Without `--from` and `--to` the command covers the last 24 hours, like the job. `--from` and `--to` are points in time
(absolute or relative to the application clock, e.g. `-2 days`), not calendar days. Without `--apply` it only checks
the range and publishes nothing.

## Adding a notification type

1. Create a class in the context that owns the event, e.g. `src/Import/Infrastructure/Notification/`, that extends `AppNotification`.
2. Declare the type with `#[NotificationDefinition]`:

```php
#[NotificationDefinition(
    type: 'import.run_finished',
    category: NotificationCategory::Imports,
    defaultChannels: [NotificationChannel::InApp, NotificationChannel::Toast],
    availableChannels: [NotificationChannel::InApp, NotificationChannel::Email, NotificationChannel::Toast],
    accessScope: NotificationAccessScope::Hospital,
)]
final class ImportRunFinishedNotification extends AppNotification
{
}
```

3. Add the translations `{type}.title`, `{type}.message` and `{type}.label` (name on the settings page) to the translation domain of the definition (default: `notification`).
   Optional: `toastGroup` (dotted identifier, needs the toast channel) collapses several toasts of the group in one poll into one; `toastGroupRoute` is the route it links to (default: unread notifications). Add `notification.toast_group.{group}.title` and `.message`; they receive `count` and one count per type of the group, named after the type with `_` for `.` (e.g. `import_failed`).
4. Publish from a subscriber of the context's own application event through `NotificationPublisherInterface`:

```php
$this->notificationPublisher->publish(new NotificationRequest(
    type: 'import.run_finished',
    recipientUserIds: [$userId],
    deduplicationKey: sprintf('import.run_finished:%s', $runId),
    parameters: ['importName' => $importName],
    action: new NotificationAction('app_import_show', ['id' => $importId]),
    scopeReferenceId: $hospitalId,
));
```

The class is found automatically: `NotificationDefinitionPass` collects every class with the attribute at container compile time and fails the build when a definition is invalid (duplicate type, default channel outside the available channels, toast without in-app, deduplication TTL not longer than 24 hours, …).

## Rules for producers

- Never store a copy of a person's name or address in `parameters`. Store the account's id as
  `NotificationRequest::SUBJECT_USER_ID` (`subjectUserId`); `NotificationSubjectResolver` fills `username` when the
  entry is read (inbox, toasts, e-mail), with the current name or "Deleted user" for a removed account (ADR 052,
  section 10). Translations use `{username}` for that name.

- **Deduplication key:** deterministic per business fact. Publishing the same key for the same recipient again within the TTL (default 7 days) creates nothing.
- **Raw values:** numbers as numbers and dates as Unix timestamps, never formatted text; the texts format them in the
  reader's locale with ICU (`{count, number}`, `{date, date, ::yMMMd}`). Values ICU cannot format are formatted by the
  type in `AppNotification::displayParameters()`, which inbox, toasts and email call with the reader's locale (#2742).
- **No raw data:** parameters and metadata contain only stable identifiers, display names the recipient may see, counts and reason codes. Never exception messages, import rows or file contents.
- **Hospital scope:** types with `accessScope: Hospital` need `scopeReferenceId` (the hospital id).
- **Role scope:** types with `accessScope: Role` declare `requiredRole` (e.g. `ROLE_ADMIN`) in the definition.
- **Errors:** invalid requests throw. Storage errors for a single recipient are logged as `notification.publish_failed` and never thrown, so they cannot change the outcome of the caller.

## Grouped notifications

A type that summarises several events in one entry uses `GroupedNotificationWriterInterface` instead of the publisher ([ADR 016](../../02-architecture/decisions/016-notification-system.md#grouped-notifications)). The type must offer the in-app channel only.

| Method | Effect |
|---|---|
| `create()` | New entry for one recipient, unread count + 1. Returns `null` when the recipient switched the type off. |
| `isEnabledFor()` | Whether the recipient currently receives the type, so that a producer can stop updating its group. |
| `replace()` | New parameters for an unread entry, optionally a new position in the inbox. The unread count stays. Returns `false` when the entry is gone, read or removed. |
| `withdraw()` | Removes an unread entry, unread count − 1. Returns `false` when the entry is gone, read or removed. |

The producer keeps its own group state and recomputes the text from its records, so a retry changes nothing. Storage errors are thrown, unlike in `publish()`, so the producer's job is retried.

## Inbox

- **Bell:** `NotificationBell` in the header shows an unread dot from `notification_recipient_state` (one primary-key lookup); the count is in its label. Its dropdown loads lazily from `/notifications/dropdown` and shows the unread count, the **5 newest unread** entries with their relative time (fewer if fewer are unread) and a link to the overview with the total number of entries.
- **Overview:** `/notifications` lists entries newest first (the gear icon top right opens the notification settings), **25 per page**, with the tabs *All* and *Unread* (`?filter=unread`). "Older" and "Newer" page with keyset cursors on `created_at, id` (`?before=` / `?after=`); filter and page are kept after every action. A notice below the list explains the retention periods.
- **Single entries:** open (`GET /notifications/{id}/open` marks the entry as read and redirects to its stored route), mark as read, remove.
- **Action bar** above the list, one place for all other actions:
  - without a selection: *mark all as read* and *remove all* (confirmation dialog). With the *Unread* filter active, *remove all* only removes unread entries; read ones stay.
  - with a selection (one by one or all on the page): *mark as read*, *remove* (confirmation) and *clear selection* (`POST /notifications/bulk`, at most 100 ids per request; ids of other users are ignored).
  - the switch between both states is the generic Stimulus controller `bulk-selection` (also used by DataTable bulk actions).
- The POST actions are CSRF-protected and only accept same-site return paths.
- **Ownership:** every query is scoped to the current user; entries of other users are not found (404).

### Toasts and polling

Types with the toast channel get a 5-minute toast window when they are published (`toast_pending_until`). The bell keeps itself current by short polling; toasts are shown only to **active** browser contexts.

- **Active** means the tab is visible and the user interacted (pointer, keyboard, scroll) within the last 10 minutes. The time of the last interaction is kept in `localStorage` (`notification:last-interaction`), so it survives navigation and is shared by the user's tabs.
- **Initial render:** every page renders `version` and the unread dot through `NotificationSnapshotProvider` and never claims toasts. Once the context is active, the Stimulus controller `notification-poll` polls immediately, then every 30–60 s (random jitter). Inactive tabs stop and resume on interaction or visibility. Page loads within 10 s of the last poll of any tab reuse it.
- **Endpoint:** `GET /notifications/poll?version=N` claims pending toasts independently of the version (`toast_claimed_at`, one conditional update, at most once per toast) and answers `204 No Content` when the version is unchanged and no toast was claimed. Otherwise the JSON carries `version`, `unreadCount`, `badgeLabel`, up to 3 toasts and a summary of further ones (`more`). Toast texts follow the inbox visibility rules: hidden entries are left out, redacted ones keep their generic text.
- **Grouping:** toasts of one answer whose types share a `toastGroup` are collapsed into one toast when there are at least two (#720). `import.completed` and `import.failed` form `import.run_outcome`: "5 imports processed, 1 failed", linking to the import list. The grouped toast takes the place of the group's first toast and the highest priority of its members, so a failure keeps the warning colour and stays until closed. Only toasts claimed in the same poll are grouped (a 30–60 s window); imports finishing minutes apart still toast separately. The inbox entries stay separate. `NotificationToastGrouper` does the work; entries of unknown types stay as they are.
- **Load:** the endpoint sends `Cache-Control: no-store`, is skipped by request analytics and Sentry tracing, and is limited to 30 requests per minute and user (`notification_poll`, `429` with `Retry-After`).
- **Tabs:** results are shared via `BroadcastChannel` (`app-notifications`), so other tabs update their badge without polling. When the version changes, a dropdown that was already opened reloads.
- **Display:** the Stimulus controller `notification-toasts` shows toasts bottom right (`#notification-toasts`, kept across Turbo visits). Severity follows the priority (low: secondary, normal: primary, high: warning, urgent: danger). High and urgent toasts use `role="alert"` and stay until closed; the others hide after 10 s unless hovered or focused. A claim means "handed to a browser", not "seen": a lost response leaves the entry only in the inbox.

### Visibility after permission changes

Permissions are checked whenever entries are rendered:

| Access scope | Viewer lost access | Shown as |
|--------------|--------------------|----------|
| `none` | – | normal entry |
| `hospital` | no `View` permission on the hospital any more | generic text without names, counts or link |
| `role` | the definition's `requiredRole` is not reachable any more | hidden |

Hospital access comes from `NotificationHospitalAccessInterface`, implemented in Allocation with `HospitalPermissionAccess`. Badge counts may lag behind permission changes until the daily recount.

### Retention

`CleanUpNotificationsMessage` runs daily at 02:45 (scheduler):

- deletes read entries 30 days after they were read, unread entries 90 days after creation, removed entries and instances without inbox entry, but only when all their deliveries reached `sent` or `failed` at least 30 days ago (removing an entry never cancels its email);
- deletes expired deduplication keys;
- recounts `unread_count` per recipient with the visibility rules above and increments `version` where it changed.

## Preferences

Users choose how they want to be notified on **Settings → Notifications** (`/settings/notifications`, `NotificationSettingsController` in the Notification context; the page uses the settings layout of the User context and is one of the areas listed in `SettingsNavigationExtension`, which feeds the tiles of the settings overview `/settings` and the section navigation of every settings page).

- **Layout:** one table per category with a column per channel (labelled *Web*, *E-Mail*, *Toast*; the in-app channel is called "Web" on the page; only channels some offered type has). The first row sets the whole category; *Set n notifications individually* expands the rows of its types. Categories with type overrides start expanded. Within a category the types follow their `position` (optional in `#[NotificationDefinition]`, default 0), then their type name.
- **One checkbox per channel** shows whether the channel is used now: for a type its own override, else the category override, else the type's default; for a category its override, else the common default of its types. When the configurable types of a category are currently set differently for a channel, the category checkbox is shown partly ticked (indeterminate), also right after loading the page.
- **Saving stores only differences** (`NotificationPreferenceMatrix::changesFor()`):
  - a category checkbox stores an override, or removes it when it matches the common default of its types;
  - a type checkbox stores an override only when it differs from what the type inherits after this save (the new category setting, else the default); an override that matches it is removed, also when the checkbox itself was not touched;
  - an untouched type without its own setting keeps following its category.
  - On the page, the Stimulus controller `notification-preferences` applies a category change to all configurable types of that channel, and marks the category as partly ticked when a single type is changed so that its types differ. Toast and web are coupled per row: ticking toast also ticks web, unticking web also unticks toast (toasts are only shown with web notifications; the resolver drops toast without in-app anyway). Saving then leaves the types without own settings, so they follow the category. Without JavaScript only the category changes; types with an own different setting keep it.
- **Disabled checkboxes:** mandatory channels (always sent) are ticked and disabled; channels of non-configurable types show their fixed state, disabled. Both carry an explanation as tooltip and as visually hidden text linked with `aria-describedby`. They are not form fields: a submitted value for them is rejected. Channels a type does not offer show a dash. A category checkbox covers only the configurable types that offer the channel and do not make it mandatory.
- **Access:** role-scoped types (e.g. `import.batch_finished`) are listed only for users with the required role (role hierarchy included). The form only accepts controls it rendered, so other types cannot be configured by a crafted request.
- **Layout details:** checkboxes and the dash of channels a type does not offer are centered in their cells. On phones (below 576 px) the channel columns are narrower and the category name and the type toggle wrap, so all channels fit at 390 px without scrolling sideways (#2093); wider tables still scroll inside `.table-responsive`.
- **Link to one type** (#1991): `/settings/notifications?type=<type>#notification-type-<type>` expands the category of that type, highlights its row (`table-primary`) and scrolls it into view (Stimulus target `linked`, because the `#…` anchor is lost when the user signs in first; the query string is kept by the login redirect). A type the page does not show for this user, or a malformed value, is ignored. Every type row carries the id `notification-type-<type>`.

Resolution when publishing, per channel: type override → category override → definition default; overrides of non-configurable types are ignored, mandatory channels are always added, and toast is dropped without in-app (`NotificationChannelResolver`). The publisher reads the overrides through `NotificationPreferenceStoreInterface` (`DbalNotificationPreferenceStore`).

Email can be chosen for types that offer it; it is delivered as described in [Email delivery](#email-delivery).

## Trying it locally

Real entries come from the producers: upload an import and let it be processed, activate a user's participation, register a user or send feedback (admin notifications), or send a monthly reminder from the admin area. With `symfony serve` and Mailpit, emails arrive at once in `dev` (delivery jobs run synchronously there).

## Storage

| Table | Purpose |
|-------|---------|
| `notification` | Inbox entry per recipient (translation keys and parameters, action route, access scope and required role, toast window) |
| `notification_deduplication` | Duplicate protection per recipient and key, independent of the inbox entry |
| `notification_recipient_state` | `version` and `unread_count` per recipient for badge and polling |
| `notification_delivery` | One external delivery (email) per instance and channel with status, attempts and reason code |
| `user_notification_preference` | Preference overrides only: `(user, scope = category or type, key, channel, enabled)`, unique per user, scope, key and channel; deleted with the user |

The publisher writes these tables with DBAL inside one transaction per recipient (a savepoint when the caller already has a transaction open), so it never flushes pending entity changes of the caller.

## Related documentation

- [ADR 016](../../02-architecture/decisions/016-notification-system.md)
- [../../02-architecture/extension-points.md](../../02-architecture/extension-points.md)
