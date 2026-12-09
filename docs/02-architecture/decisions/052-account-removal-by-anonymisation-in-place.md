# ADR 052: Account removal by anonymisation in place, and removal of a hospital's data

**Status:** proposed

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
#1575, #1576, #1539) and the audit log retention in D10 (#1573). This ADR records both decisions and the details
needed to implement them.

The complete list of places with personal data or a reference to an account is
[personal-data-inventory.md](../../04-features/user/personal-data-inventory.md). It is part of this decision: the
anonymisation, the overview for users (#1576) and its test use it.

## Decision

### 1. Removing an account anonymises it in place

The `user` row and its id stay. A new nullable column `deleted_at` marks the account as removed; the migration sets
it for nobody. In one transaction:

- **The account row** loses every personal value: `username` and `email` become `deleted-<id>`, `display_name`,
  locale, two-factor secret, backup codes and lock time are cleared, the password becomes the hash of a random value,
  roles become empty, the account is disabled and not verified, login links and the monthly reminder are switched
  off.
- **Personal state is deleted**: password reset requests, preferences, notifications and their state, onboarding
  progress, import milestones, the activity projection (ADR 014), favourites, reactions, help votes, cookie consents,
  hospital and encounter access grants, and the acceptances of the terms of use.
- **Personal values elsewhere are anonymised**: IP address and user agent in the metadata of the person's audit
  entries, the personal fields in `changes` of audit entries about the account and of reminder dispatches to the
  old address, the copied reminder address, the username in other people's notifications, the user agent and guest
  address of the person's feedback, the person's raw analytics rows and login failure hashes. The inventory names
  each column.
- **References stay**: imports, import runs, master data, encounter decisions, posts, comments, research records,
  feedback, hospital requests and the audit actor keep the id. Wherever such a reference is shown, the UI shows
  "Deleted user" / "Gelöschter Benutzer" instead of `deleted-<id>`, as comments do since #1676.

Sessions, remember-me cookies and login links end because their checks depend on the changed username, password
and e-mail (see the inventory). No grace period, no way back: the anonymisation cannot be undone, and running it
twice changes nothing more (idempotent).

### 2. Removed accounts are excluded from active use

Queries that list or select active people exclude `deleted_at IS NOT NULL` explicitly, without a global Doctrine
filter (historical relations and the audit log must still resolve the row): user lists and searches outside the
admin, hospital and grant selectors, notification and reminder recipients, Board members and research recipients,
profile pages (404). The admin user list shows removed accounts only with a filter. Authentication refuses them
(disabled account in `UserAccountStatusChecker`).

### 3. Who may remove an account

- **The person**, in the account settings (#1575): password confirmation (and the second factor when enabled) and
  typing the username, with a list of what happens, like the encounter key change. Immediate.
- **Administrators**, in the backend: action "Anonymise" with the same confirmation by typing the username, audited
  with the intent `user.anonymised`.
- Blocked for the last administrator and for the owner of a hospital (the owner transfers the role first, D6;
  for the admin action see open question Q1).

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
and the IP address and user agent of that person at once (section 1). This supersedes "Entries are not deleted
automatically" in the audit log docs only for these two keys; entries are still never deleted.

### 6. Removing a hospital's data (#1539)

The hospital master record stays (its existence is public); all data of the hospital is deleted: imports with
source files and rejected rows, allocations, closures, MCI cases, encounters and ED visits with their imports,
decisions, matches and samples, the hospital's projection rows and the materialized views (refreshed afterwards),
KPI rows, grants, assignment requests, reminder dispatches, terms acceptances of the hospital and notifications
about it. Audit entries stay. The action sits in a danger zone on the hospital page, with a preview of the affected
counts, confirmation by typing the hospital name and an irreversible notice; afterwards a report with the counts.
Allowed for administrators and the hospital's owner (responsible person). Import data removers and
`ImportDeletionRefusedException` (extension points) are reused; encounter data, which survives an import deletion
today, gets its own remover. The effect on statistics (population, scope, comparison groups that fall below the
minimum of three hospitals) is stated in the implementing pull request as AGENTS.md requires. Data in backups stays
until the backup retention ends (planned: up to 90 days).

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

## Alternatives

1. **Soft delete keeping the values (#553 as proposed).** Rejected: keeps personal data the terms promise to remove.
2. **Hard delete with `ON DELETE SET NULL` everywhere.** Rejected: loses "same account" across imports and
   decisions, needs nullable columns in many tables and still leaves copies in audit `changes`, metadata and
   notifications.
3. **Pseudonymise with a separate pseudonym table.** Rejected: the id already is a stable pseudonym once the row
   holds no personal values; a second key adds a re-identification table without benefit.
4. **Grace period before removal.** Rejected by D6: removal is immediate.

## Open questions (to be answered before acceptance)

- **Q1 Owner removed by an administrator.** Block until the role is transferred (as for self-service), or clear
  `hospital.owner_id` and leave the hospital without a responsible person?
- **Q2 Last administrator / self-service by administrators.** Administrators may delete their own account unless they
  are the last one?
- **Q3 Hospital removal and the audit log.** Audit entries of deleted rows (`ImportReject`, `Allocation`,
  `ClosureInterval`, `MciCase`, `Assessment`, …) hold data values in `changes`. Keep them as they are, or clear
  `changes` of entries whose entity was removed with the hospital (action, entity, time stay)?
- **Q4 Running research requests.** Requester, Board member or release recipient removes the account while a request
  or release is active: withdraw the request / end the release, or keep it running?
- **Q5 Terms acceptances.** Delete the acceptance of the terms of use, but keep the upload authority (#1565) as proof
  that the hospital's data was uploaded with authority?
- **Q6 Saved explorer views.** Delete private views of the person, keep shared ones with "Deleted user"?
- **Q7 Feedback messages and free text.** Keep the message text of the person's feedback (like comments), or delete
  it?
- **Q8 Hospital assignment requests.** Delete pending requests of the person, keep decided ones including the
  comment?
- **Q9 Rate limiter keys.** Reset the limiters keyed by username or e-mail on removal, or let them expire (at most
  24 hours)?
- **Q10 Logs and backups.** Document only (retention of the host and the backups), no further action?
- **Q11 Hospital removal and research.** Data extracts already released contain the hospital's data; only document
  this?
