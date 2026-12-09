# ADR 052: Account removal by anonymisation in place, and removal of a hospital's data

**Status:** accepted

## Context

Accounts can only be removed by a hard delete today (`app:user:delete`, the admin delete action,
`DoctrineAdministrativeUserService::delete()`). The foreign keys decide what happens: some references become `NULL`
(`audit_log.actor_id`, comments, research records), some rows cascade (grants, notifications, preferences), and many
references have no rule at all, so the delete fails with "referenced" for everybody who ever imported data, edited
master data or created a hospital. Personal values copied elsewhere (audit `changes`, IP and user agent in audit
metadata, the reminder recipient address, usernames in notifications) stay after a hard delete.

The revised terms of use (2026-11-24) promise three things this cannot keep:

- people can delete their own account at once (#1575) and see which personal data is stored (#1576);
- uploaded data belongs to the hospital and stays when the uploader leaves;
- a hospital that leaves the project can have all its data removed (#1539).

#553 originally proposed a soft delete (`deletedAt`, the row keeps its values). A soft delete keeps the personal data,
which the terms rule out. The maintainer decided the model in D6 (v0.4-beta triage, 2026-12-02, posted on #553,
#1575, #1576, #1539), the audit log retention in D10 (#1573), and the details in the answers Q1–Q13 below
(2026-12-09). This ADR records them.

The complete list of places with personal data or a reference to an account is
[personal-data-inventory.md](../../04-features/user/personal-data-inventory.md). It is part of this decision: the
anonymisation, the overview for users (#1576) and its test use it.

## Decision

### 1. Removing an account anonymises it in place

The `user` row and its id stay. A new nullable column `deleted_at` marks the account as removed; the migration sets
it for nobody. In one transaction:

- **The account row** loses every personal value: `username` becomes `deleted-<id>` and `email`
  `deleted-<id>@deleted.invalid` (the column is validated as an e-mail address; `.invalid` is reserved and never
  delivered, Q12). Display name, locale, two-factor secret, backup codes and lock time are cleared, the password
  becomes the hash of a random value, roles become empty, the account is disabled and not verified, login links and
  the monthly reminder are switched off. Registration and username changes refuse names starting with `deleted-`,
  so nobody can pose as a removed account.
- **Personal state is deleted**: password reset requests, preferences, notifications and their state, onboarding
  progress, import milestones, the activity projection (ADR 014), favourites, reactions, help votes, cookie consents,
  hospital and encounter access grants, the acceptances of the terms of use (the upload authority of #1565 stays as
  proof for the hospital's uploads, Q5), saved explorer views the person created, private and shared (Q6), and the
  person's pending hospital assignment requests (decided ones stay, Q8).
- **Running research work ends** (Q4): active releases to the person end, open data extract requests of the person
  are withdrawn. Votes, comments, events and finished requests stay.
- **Personal values elsewhere are anonymised**: IP address and user agent in the metadata of the person's audit
  entries, the personal fields in `changes` of audit entries about the account and of reminder dispatches to the old
  address, the copied reminder address, the username in other people's notifications, the user agent and guest
  address of the person's feedback (the message text stays, like comments, Q7), the person's raw analytics rows and
  login failure hashes. The inventory names each column.
- **References stay**: imports, import runs, master data, encounter decisions, posts, comments, research records,
  feedback, decided hospital requests and the audit actor keep the id. Wherever such a reference is shown, the UI
  shows "Deleted user" / "Gelöschter Benutzer" instead of `deleted-<id>`, as comments do since #1676.

Sessions, remember-me cookies and login links end because their checks depend on the changed username, password
and e-mail (see the inventory). Rate limiter state keyed by the old username or e-mail expires on its own within at
most 24 hours (Q9). No grace period, no way back: the anonymisation cannot be undone, and running it twice changes
nothing more (idempotent).

### 2. Removed accounts are excluded from active use

Queries that list or select active people exclude `deleted_at IS NOT NULL` explicitly, without a global Doctrine
filter (historical relations and the audit log must still resolve the row): user lists and searches outside the
admin, hospital and grant selectors, notification and reminder recipients, Board members and research recipients,
profile pages (404). The admin user list shows removed accounts only with a filter. Authentication refuses them
(disabled account in `UserAccountStatusChecker`).

### 3. Who may remove an account

- **The person**, in the account settings (#1575): password confirmation (and the second factor when enabled) and
  typing the username, with a list of what happens, like the encounter key change. Immediate. Administrators may
  remove their own account too (Q2).
- **Administrators**, in the backend: action "Anonymise" with the same confirmation by typing the username, audited
  with the intent `user.anonymised`.
- Both are blocked for the last administrator and for the owner of a hospital: the owner transfers the role first,
  also when an administrator removes the account (Q1).

### 4. Hard delete stays for spam accounts

The admin hard delete and `app:user:delete` stay for registrations without history and are only offered when the
account has no rows in the tables the inventory lists as *kept* (imports, hospital relations, comments, posts,
research records, audit actor, …). The check is explicit and lists what blocks the delete; the foreign keys with
`ON DELETE SET NULL` (#2104) stay as a safety net only. The console command follows the console conventions
(preview by default, `--apply` to write).

### 5. Audit log (D10, #1573)

Action, entity, time, outcome, actor id and field changes stay. IP address and user agent (`metadata.clientIp`,
`metadata.userAgent`) are removed from all entries older than 90 days by a scheduled job (full removal of both keys).
Personal values of active accounts stay in `changes` until the account is anonymised; the anonymisation removes them
and the IP address and user agent of that person at once (section 1). Entries are still never deleted.
[audit-log.md](../../05-operations/audit-log.md) is updated with the implementation (today it says that entries are
not changed automatically and that `actor_id` becomes `NULL` when a user is deleted).

### 6. Removing a hospital's data (#1539)

The hospital master record stays (its existence is public); all data of the hospital is deleted:

- imports with source files and rejected rows, allocations, MCI cases;
- closures and their derived rows (`closure_interval`, `closure_event`, `closure_analysis_interval`,
  `closure_relation_candidate`, `closure_rebuild_request`, `closure_volume_hour`, `closure_volume_population_hour`);
- encounters and ED visits with their imports, key state, decisions, pending assignments, matches, carry-overs and
  validation samples;
- the hospital's rows in `allocation_stats_projection` and `kpi_daily`; the materialized views are refreshed
  afterwards (ADR 001, [projection-and-materialized-views.md](../../04-features/statistics/projection-and-materialized-views.md));
- hospital and encounter grants, assignment requests, reminder dispatches, terms acceptances of the hospital
  (upload authority) and notifications about it.

Audit entries stay, but entries whose entity was removed with the hospital lose their `changes`; action, entity,
time, actor and outcome stay (Q3). The action sits in a danger zone on the hospital page, with a preview of the
affected counts, confirmation by typing the hospital name and an irreversible notice; afterwards a report with the
counts. Allowed for administrators and the hospital's owner (responsible person). Import data removers and
`ImportDeletionRefusedException` (extension points) are reused; encounter data, which survives an import deletion
today, gets its own remover. The effect on statistics (population, scope, comparison groups that fall below the
minimum of three hospitals) is stated in the implementing pull request as AGENTS.md requires. Data in backups stays
until the backup retention ends (90 days, Q10); data extracts already released to researchers (ADR 045) are outside
the platform's reach and only documented (Q11).

### 7. No new copies of names and addresses

Two places copy personal values today: notifications store the username in their translation `parameters`, and
monthly reminder dispatches store the recipient's e-mail address. A copy goes stale when the person changes the
username, and every copy has to be found again on removal. Both are switched to references.

**Notifications.** New notifications store the id of the account they are about (`subjectUserId`) instead of
`username`. A resolver in the Notification context fills `username` when the text is rendered (inbox, dropdown,
poll and toasts, delivery announcer): the current username, or "Deleted user" for a removed account. It loads all
accounts of a page in one query. E-mails already read the account when they are sent and do not change. One data
migration converts the stored rows in SQL:

| Notification | Account id from | Migration |
|---|---|---|
| user registered | `parameters.userId` (already stored) | remove `username` |
| feedback received | `feedback.submitted_by_id` through `parameters.feedbackId` | set `subjectUserId`, remove `username`; guest feedback has none |
| hospital assignment request | `hospital_assignment_request.requester_id` through `metadata.reference` (`hospital_assignment_request:<id>`) | set `subjectUserId`, remove `username` |
| encounter key change | not stored (the event only names the actor) | the event gets the actor id for new rows; old rows keep `username` |

Old rows that keep a stored `username` are shown as stored (the resolver only fills it when an id is present), are
covered by the anonymisation (matching values are replaced), and disappear with the notification retention (unread
entries after 90 days, read ones 30 days after reading). The fallback can be removed one release later.

**Monthly reminder dispatches.** `recipient_email` is replaced by a nullable `recipient_id` (foreign key to `user`,
`ON DELETE SET NULL`). The migration fills it by matching the stored address to `user.email` (case-insensitive) and
then drops `recipient_email`; rows without a match (the address changed since, or the account was deleted) keep
hospital, period and status without a recipient. Sending still reads the address from the owner at that moment; the
admin view shows the account, or "Deleted user". New audit entries record the recipient as an account reference;
the address in older entries is anonymised as in section 1.

## Consequences

**Positive**

- Self-service deletion becomes possible for everybody, including people with imports and decisions; nothing fails
  on a foreign key.
- Imports, decisions and the audit trail stay traceable to "the same former account" without naming the person.
- One list (the inventory) drives the anonymisation, the overview for users and a test against forgotten fields.

**Negative**

- Every new personal field or reference to `user` needs an entry in the inventory and a rule in the anonymisation;
  the planned test (#1576) enforces this.
- Every query for active people must exclude removed accounts explicitly; a forgotten filter shows `deleted-<id>`
  (mitigated by the display name extension showing "Deleted user").
- Free text written by or about the person (posts, comments, request texts, feedback messages) is not searched.
- Logs, backups and data that already left the platform keep their copies until their own retention ends.
- The anonymisation is irreversible; a mistaken admin action cannot be undone except from a backup.
- An owner who leaves needs someone to take over the hospital first.

## Alternatives

1. **Soft delete keeping the values (#553 as proposed).** Rejected: keeps personal data the terms promise to remove.
2. **Hard delete with `ON DELETE SET NULL` everywhere.** Rejected: loses "same account" across imports and
   decisions, needs nullable columns in many tables and still leaves copies in audit `changes`, metadata and
   notifications.
3. **Pseudonymise with a separate pseudonym table.** Rejected: the id already is a stable pseudonym once the row
   holds no personal values; a second key adds a re-identification table without benefit.
4. **Grace period before removal.** Rejected by D6: removal is immediate.

## Answered questions (maintainer, 2026-12-09)

| # | Question | Answer |
|---|----------|--------|
| Q1 | Owner removed by an administrator | blocked until the role is transferred |
| Q2 | Administrators removing their own account | allowed, except the last administrator |
| Q3 | Audit entries of rows removed with a hospital | `changes` cleared, the entry stays |
| Q4 | Running research work of a removed account | releases end, open requests are withdrawn |
| Q5 | Terms acceptances | terms of use deleted, upload authority kept |
| Q6 | Saved explorer views | all views the person created are deleted, private and shared |
| Q7 | Feedback message text | kept, like comments |
| Q8 | Hospital assignment requests | pending deleted, decided kept with "Deleted user" |
| Q9 | Rate limiter keys | expire on their own |
| Q10 | Logs and backups | documented only, 90 days |
| Q11 | Released data extracts with a removed hospital's data | documented only |
| Q12 | E-mail of a removed account | `deleted-<id>@deleted.invalid`, because the column is validated as an e-mail |
| Q13 | Order of implementation | #553, #1575, #1576, #1539, #1573, #1574; #1571 in parallel |
