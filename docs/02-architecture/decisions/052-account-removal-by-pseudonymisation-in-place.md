# ADR 052: Account removal by pseudonymisation in place, and removal of a hospital's data

**Status:** accepted (amended by #2464: plugins contribute their references to accounts, see the amendment at the end)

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

At the same time the platform has to stay traceable. It produces statistics for comparison and research, so it must
remain possible to say which account imported a file, when, with which permissions, who changed master data and who
made a matching decision. These facts are recorded as references to the account id and in the audit log.

#553 originally proposed a soft delete (`deletedAt`, the row keeps its values). A soft delete keeps the personal data,
which the terms rule out. The maintainer decided the model in D6 (v0.4-beta triage, 2026-12-02, posted on #553,
#1575, #1576, #1539), the audit log retention in D10 (#1573), and the details on 2026-12-09, including the terminology and the data
protection framing. This ADR records them.

**Terminology.** The removal keeps the account id and every reference to it (`user.id`, `audit_log.actor_id`,
`created_by_id` and similar columns), so that historical records keep belonging to the same former account. Taking
the project context and the organisational setting into account, the person behind an id can still be identifiable
with reasonable effort (for example from the time and content of a hospital's imports). The result is therefore
**pseudonymisation**, not anonymisation: the remaining references stay personal data in pseudonymised form. This ADR
uses "pseudonymise" for the removal of an account and "remove" or "clear" for single values that are deleted.

The complete list of places with personal data or a reference to an account is
[personal-data-inventory.md](../../04-features/user/personal-data-inventory.md). It is part of this decision: the
pseudonymisation, the overview for users (#1576) and its test use it.

## Decision

### 1. Removing an account pseudonymises it in place

The `user` row and its id stay. A new nullable column `deleted_at` marks the account as removed; the migration sets
it for nobody. In one transaction:

- **The account row** loses every direct identifier and personal value: `username` becomes `deleted-<id>` and
  `email` `deleted-<id>@deleted.invalid` (the column is validated as an e-mail address; `.invalid` is reserved and
  never delivered). Display name, locale, two-factor secret, backup codes and lock time are cleared, the
  password becomes the hash of a random value, roles become empty, the account is disabled and not verified, login
  links and the monthly reminder are switched off. Registration and username changes refuse names starting with
  `deleted-`, so nobody can pose as a removed account.
- **Personal state is deleted**: password reset requests, preferences, notifications and their state, onboarding
  progress, import milestones, the activity projection (ADR 014), favourites, reactions, help votes, cookie consents,
  hospital and encounter access grants, the acceptances of the terms of use (the upload authority of #1565 stays as
  proof for the hospital's uploads, with only the values listed below), saved explorer views the person created, private and shared, and the
  person's pending hospital assignment requests (decided ones stay).
- **Running research work ends**: active releases to the person end, open data extract requests of the person
  are withdrawn. Votes, comments, events and finished requests stay.
- **Personal values elsewhere are removed**: IP address and user agent in the metadata of the person's audit entries,
  the personal fields in `changes` of audit entries about the account and of reminder dispatches to the old address,
  the copied reminder address, the username in other people's notifications, the user agent and any e-mail address
  stored with the person's feedback, the person's raw analytics rows and login failure hashes. The inventory names
  each column.
- **References stay** as the pseudonymous historical reference: imports, import runs, master data, encounter
  decisions, posts, comments, research records, feedback, decided hospital requests and the audit actor keep the id
  (section 2).

**Retained upload authority.** An upload authority (`terms_acceptance` with `kind = upload_authority`) stays
with only what shows that the hospital's uploads were authorised: the pseudonymous account id, the hospital, the
kind, the version of the accepted text, the time of acceptance, and the language and SHA-256 hash of the text that
was published then (`locale`, `content_hash`, which together identify the accepted wording). It holds no name,
e-mail address, IP address or user agent, and the removal adds none. It is deleted with the hospital's data
(section 9). How long it may be kept is part of the data protection review (open question 2).

Sessions, remember-me cookies and login links end because their checks depend on the changed username, password
and e-mail (see the inventory). Rate limiter state keyed by the old username or e-mail expires on its own within at
most 24 hours. No grace period, no way back: the pseudonymisation cannot be undone, and running it twice changes
nothing more (idempotent).

### 2. Access to historical account references

The account id stays the only historical reference. No mapping table, stored pseudonym or other means to link a
removed account back to a person is introduced, and the removal keeps no copy of the cleared values.

- **Regular frontend:** a removed account is shown as "Deleted user" / "Gelöschter Benutzer", with the neutral
  avatar icon. Neither the id nor `deleted-<id>` is shown, profile pages answer 404, and nothing lets a visitor tell
  two removed accounts apart.
- **Administrators only:** the admin detail views and the audit log (`ROLE_ADMIN`, see
  [audit-log.md](../../05-operations/audit-log.md#access-and-sensitive-data)) show the id, so an administrator can
  see that several records belong to the same former account.
- **Purpose:** scientific integrity and reproducibility of the statistics, traceability of imports, permissions and
  decisions, and administrative error analysis. The references are not used for any other purpose.

### 3. Removed accounts are excluded from active use

Queries that list or select active people exclude `deleted_at IS NOT NULL` explicitly, without a global Doctrine
filter (historical relations and the audit log must still resolve the row): user lists and searches outside the
admin, hospital and grant selectors, notification and reminder recipients, Board members and research recipients,
profile pages (404). The admin user list shows removed accounts only with a filter. Authentication refuses them
(disabled account in `UserAccountStatusChecker`).

### 4. Who may remove an account

- **The person**, in the account settings (#1575): password confirmation (and the second factor when enabled) and
  typing the username, with a list of what happens, like the encounter key change. Immediate. Administrators may
  remove their own account too, except the last one.
- **Administrators**, in the backend: action "Remove account" with the same confirmation by typing the username.
- Both are blocked for the last administrator and for the owner of a hospital: the owner transfers the role first,
  also when an administrator removes the account.

### 5. The removal itself is audited

The existing audit of a user change would record the cleared values as `old` in `changes` and so store them again.
The removal therefore suppresses the field-level audit of its own writes (`AuditContext::pushSuppressedEntityAudit()`,
as the import does for bulk entities) and writes one explicit entry instead:

| Field | Content |
|---|---|
| `entity_class`, `entity_id` | `User` and the id of the removed account (the pseudonymous reference) |
| `actor_id` | the account itself (self-removal) or the administrator |
| `occurred_at` | time of the removal |
| intent | `user.account_removed` |
| `metadata` | `trigger` (`self` or `admin`), `routine_version` (version of the removal routine, raised whenever the inventory or the steps change), `outcome` (`success` or `failed`), `failed_step` (name of the step that failed, only on failure), the number of rows per step |

The entry holds no cleared value (no username, e-mail, display name) and, for a self-removal, no IP address or user
agent of the person. The removal runs in one transaction, so a failed step rolls back all others; the entry for a
failed attempt is written after the rollback, outside the transaction, and the account stays unchanged. A second run
after a success writes nothing new.

### 6. Comments and other user-generated content stay

Posts, blog comments, research comments and votes, feedback messages and other contributions stay unchanged, with
"Deleted user" as author. Threads can hold scientifically relevant context, removing single contributions breaks
the replies that follow them, and the authorship stays traceable through the pseudonymous reference. The removal
does not search or change free text.

- **Exception on request:** when a justified request names personal details in a single contribution, an
  administrator redacts them by hand. This is a manual exception, not part of the removal routine; the redaction
  rules below apply.
- **Feedback:** an e-mail address stored with feedback is removed with the account; the feedback itself stays as
  long as it is needed.
- **Prevention:** forms with free text that others read (data extract requests and their comments, hospital
  assignment requests) show a hint not to enter phone numbers, private e-mail addresses or other contact details
  that are not needed. No automatic redaction of free text is introduced.

**Redaction without copies in the audit log.** Blog comments (`PostComment`) and research comments
(`DataRequestComment`) are audited, so the entry that created a comment already holds its text in
`changes.content.new` or `changes.body.new`, and an ordinary edit would store the removed text again as `old`. A
redaction therefore, for both kinds of comment and in one transaction:

1. changes the text while the field-level audit of the comment class is suppressed
   (`AuditContext::pushSuppressedEntityAudit()`, the mechanism the import and the account removal use), so no entry
   with the old text is written;
2. replaces the text in the earlier audit entries of that comment (`entity_class` and `entity_id` of the comment) by
   `null`, as the account removal does for personal values;
3. writes one explicit entry with the intent `comment.redacted`: the comment as entity, the administrator as actor,
   the time, and in `metadata` a reason category (`personal_data`, `contact_details`, `third_party`, `other`) and the
   number of earlier entries changed. The entry holds neither the removed nor the new text and no free-text reason.

The comment shows a short note that it was redacted by an administrator. Making the content fields
`#[AuditSensitive]` instead was not chosen: it would also mask the text of every new comment in the audit log.

### 7. Hard delete stays for spam accounts

The admin hard delete and `app:user:delete` stay for registrations without history and are only offered when the
account has no rows in the tables the inventory lists as *kept* (imports, hospital relations, comments, posts,
research records, audit actor, …). The check is explicit and lists what blocks the delete; the foreign keys with
`ON DELETE SET NULL` (#2104) stay as a safety net only. The console command follows the console conventions
(preview by default, `--apply` to write). *Amended 2026-12-13 (#2501): both paths go through
`AdministrativeUserService::delete()`, which first runs the account removal participants of section 1, so a hard
delete clears the same personal values outside the account row as the pseudonymisation, the audit `changes` about the
account included. The deletion's audit entry names the account by its id only. What stays is listed in the personal
data inventory.* *Amended 2026-12-15 (#2503): `app:user:delete` does not preview; it shows the account and asks for an
interactive confirmation, and refuses to run with `--no-interaction`, like the other interactive `app:user:*`
commands ([console-commands.md](../../06-reference/console-commands.md)).*

### 8. Audit log (D10, #1573)

The audit log is not only a technical debugging aid: it records who imported which file when, with which
permissions, which administrative and domain changes were made and which matching decisions were taken. It is part
of the scientific integrity and reproducibility of the platform.

- **Kept:** `actor_id`, `occurred_at`, action, affected entity, intent and outcome, and the domain information of the
  event (field changes). `actor_id` is the pseudonymous historical reference of section 2, not connection metadata.
- **Removed after 90 days for all entries:** technical connection metadata, `metadata.clientIp` and
  `metadata.userAgent`, by a scheduled job (full removal of both keys); further connection metadata of the same kind
  would follow the same rule.
- **Removed on account removal:** personal field values in `changes` of the entries listed in the inventory, and the
  IP address and user agent of the person's entries at once (section 1). The entry itself, its action, entity and
  time stay, so it keeps its meaning.
- **No blanket retention period:** entries are not deleted, and this ADR sets no deletion period for the audit log
  as a whole. How long entries may be kept is part of the data protection review (open question 2 below).

[audit-log.md](../../05-operations/audit-log.md) is updated with the implementation (today it says that entries are
not changed automatically and that `actor_id` becomes `NULL` when a user is deleted).

### 9. Removing a hospital's data (#1539)

The hospital master record stays (its existence is public); all data of the hospital is deleted:

- imports with source files and rejected rows, allocations, MCI cases;
- closures and their derived rows (`closure_interval`, `closure_event`, `closure_analysis_interval`,
  `closure_relation_candidate`, `closure_rebuild_request`, `closure_volume_hour`, `closure_volume_population`,
  `closure_volume_population_hour`);
- encounters and ED visits with their imports, key state, decisions, pending assignments, matches, carry-overs and
  validation samples;
- the hospital's rows in `allocation_stats_projection` and `kpi_daily`; the materialized views are refreshed
  afterwards (ADR 001, [projection-and-materialized-views.md](../../04-features/statistics/projection-and-materialized-views.md));
- hospital and encounter grants, assignment requests, reminder dispatches, terms acceptances of the hospital
  (upload authority) and notifications about it.

**Beyond the relational database.** The removal must cover every place where the hospital's data can be held, not
only the tables above. The #1539 implementation assesses and documents each of them, with how it is removed or why
it needs no action:

- files: import source files and rejected rows (`var/imports`, `var/imports/rejects`), encounter upload files,
  research exports (`var/research/exports`), and temporary exports and generated reports;
- caches (`cache.app` and other pools, and Redis or another adapter where an installation configures one) that hold
  query results or rendered pages with the hospital's data;
- pending and failed Messenger messages (`messenger_messages`, `messenger_failure`) that carry the hospital's id or
  data, so that no queued job writes data back after the removal;
- external monitoring and error tracking (Sentry, ADR 034) where events may contain the hospital's data; the removal
  report names what cannot be removed from the platform;
- data stored by plugins (for example the ED visit plugin): every plugin must provide a remover for its data through
  the existing extension points (import data removers, the encounter remover of this section); a plugin without
  hospital data provides one that removes nothing. A test fails for an installed plugin without a remover.
  *Amended 2026-12-22 (#2888): every plugin also declares its tables with hospital or personal data, and the application
  stores the list. For a plugin removed with its data kept, the removal deletes the hospital's rows of those tables in
  batches and empties their audit changes, without the plugin's code.*

Audit entries stay, but entries whose entity was removed with the hospital lose their `changes`; action, entity,
time, actor and outcome stay. The action sits in a danger zone on the hospital page, with a preview of the
affected counts, confirmation by typing the hospital name and an irreversible notice; afterwards a report with the
counts. Allowed for administrators and the hospital's owner (responsible person). *Amended 2026-12-13 (#2515): on the
hospital page everyone, administrators included, also confirms with the current password and, when two-factor
authentication is on, a code, as for the removal of the own account in section 4; the same per-account attempt limit
applies to both. The console command `app:hospital:remove-data` keeps the confirmation by the hospital name.* Import data removers and
`ImportDeletionRefusedException` (extension points) are reused; encounter data, which survives an import deletion
today, gets its own remover. The effect on statistics (population, scope, comparison groups that fall below the
minimum of three hospitals) is stated in the implementing pull request as AGENTS.md requires. Backups and data
extracts that were already released are covered in the data protection section below.

### 10. No new copies of names and addresses

Two places copy personal values today: notifications store the username in their translation `parameters`, and
monthly reminder dispatches store the recipient's e-mail address. A copy goes stale when the person changes the
username, and every copy has to be found again on removal. Both are switched to references.

**Notifications.** New notifications store the id of the account they are about (`subjectUserId`) instead of
`username`. A resolver in the Notification context (`NotificationSubjectResolver`) fills `username` when an entry is
read for the inbox, the dropdown, toasts and e-mails: the current username, or "Deleted user" for a removed account,
in the recipient's language for e-mails. It loads all accounts of a list in one query. One data migration converts the
stored rows in SQL:

| Notification | Account id from | Migration |
|---|---|---|
| user registered | `parameters.userId` (already stored) | remove `username` |
| feedback received | `feedback.submitted_by_id` through `parameters.feedbackId` | set `subjectUserId`, remove `username`; guest feedback has none |
| hospital assignment request | `hospital_assignment_request.requester_id` through `metadata.reference` (`hospital_assignment_request:<id>`) | set `subjectUserId`, remove `username` |
| ownership transferred (to the previous owner) | the request's requester, the new owner, through `metadata.reference` | set `subjectUserId`, remove `newOwner`; the translations use `username` |
| encounter key change | not stored (the event only names the actor) | the event gets the actor id for new rows; old rows keep `username` |

Old rows that keep a stored `username` are shown as stored (the resolver only fills it when an id is present), are
covered by the removal (matching values are replaced), and disappear with the notification retention (unread
entries after 90 days, read ones 30 days after reading). The fallback can be removed one release later.

**Monthly reminder dispatches.** `recipient_email` is replaced by a nullable `recipient_id`: a plain id without foreign
key, because Engagement does not depend on User (Deptrac); the history check of the hard delete (section 7) counts it
explicitly. The migration fills it by matching the stored address to `user.email` (case-insensitive) and
then drops `recipient_email`; rows without a match (the address changed since, or the account was deleted) keep
hospital, period and status without a recipient. Sending still reads the address from the owner at that moment; the
admin view shows the account, or "Deleted user". New audit entries record the recipient as an account reference;
the address in older entries is removed as in section 1.

## Data protection considerations and open legal questions

This ADR describes the technical implementation of account removal and of the removal of a hospital's data. It is
not a final legal assessment of the processing behind it.

- After an account is removed, the remaining references (`user.id`, `actor_id`, `created_by_id` and similar) are
  still personal data in pseudonymised form (see *Terminology*).
- That the platform can technically keep these references does not by itself make keeping them lawful. This ADR
  claims no legal basis and no exception from the right to erasure (Art. 17 GDPR).
- Retention periods named here are technical settings decided by the maintainer (90 days for IP address and user
  agent in the audit log, D10; the planned backup retention of up to 90 days; the notification retention). They
  are not the result of a legal review.
- Data outside the platform's reach is documented, not removed: application logs and backups keep their copies until
  their retention ends (90 days), and data extracts already released to researchers (ADR 045) contain a removed
  hospital's data. Derived data inside the platform (projection, materialized views, KPI rows) is removed or
  refreshed with the hospital's data (section 9).

**Implementation and legal approval.** Technical implementation and testing proceed on the basis of this ADR.
Accepting this architectural decision is not a legal approval of the processing behind it. The open questions below
are answered through the project's data protection governance before the processing they concern is formally
approved for production; the answers may require changes to this ADR. This is no development freeze.

The following questions are **open** and need a separate review with a data protection officer or another qualified
body.

1. Which legal bases cover the processing and the further retention of historical account references after an
   account is removed?
2. Which retention requirements apply to audit entries and administrative records, including the removal entry of
   section 5, the redaction entries of section 6 and the upload authority kept under section 1?
3. Which legal requirements apply to removing a hospital's data, including derived data, backups and extracts that
   were already exported?
4. How are the data protection responsibilities divided between the platform operator and the participating
   institutions (for example controller, joint controllers or processor)?

## Implementation notes

- The removal routine has a version constant that is stored in the audit entry (section 5); it is raised whenever the
  inventory or the steps change. Tests compare the inventory with the mapping (#1576) and check which fields are
  cleared and which stay.
- The removal suppresses the field-level audit of its own writes; a test asserts that no cleared value appears in
  any audit entry written by the removal.
- Tests check that the regular frontend shows neither the id nor `deleted-<id>` of a removed account (section 2).
- Blog comments can only be deleted in the admin today (`PostCommentCrudController` disables editing), and research
  comments cannot be edited at all. The redaction of section 6 is a dedicated admin action for both (not a general
  edit form), planned as a separate step. Its tests check that no audit entry holds the removed text afterwards,
  neither a new one nor the entry that created the comment, and that the `comment.redacted` entry carries entity,
  actor, time and reason category.
- Tests of the account removal check that the retained upload authority holds only the values of section 1.
- The hospital removal (#1539) documents the assessment of storage beyond the database (section 9) in its pull
  request and in the operations docs; tests cover files, queued messages and plugin data with a small fixture.
- The hints of section 6 are form help texts in the owning contexts (Research, Allocation), in English and German.

## Consequences

**Positive**

- Self-service deletion becomes possible for everybody, including people with imports and decisions; nothing fails
  on a foreign key.
- Imports, decisions and the audit trail stay traceable to "the same former account" without naming the person,
  which keeps the statistics reproducible.
- One list (the inventory) drives the pseudonymisation, the overview for users and a test against forgotten fields.
- The removal leaves its own audit entry, so it can be shown that and how it was carried out.

**Negative**

- The remaining references are personal data in pseudonymised form; their retention depends on the open legal
  questions and may have to change.
- Every new personal field or reference to `user` needs an entry in the inventory and a rule in the removal; the
  planned test (#1576) enforces this.
- Every query for active people must exclude removed accounts explicitly; a forgotten filter shows `deleted-<id>`
  (mitigated by the display name extension showing "Deleted user").
- Free text written by or about the person (posts, comments, request texts, feedback messages) is not searched;
  personal details in it are only redacted by hand on request.
- Logs, backups and data that already left the platform keep their copies until their own retention ends.
- The removal is irreversible; a mistaken admin action cannot be undone except from a backup.
- An owner who leaves needs someone to take over the hospital first.

## Alternatives

1. **Soft delete keeping the values (#553 as proposed).** Rejected: keeps personal data the terms promise to remove.
2. **Hard delete with `ON DELETE SET NULL` everywhere.** Rejected: loses "same account" across imports and
   decisions, which the statistics need for traceability, needs nullable columns in many tables and still leaves
   copies in audit `changes`, metadata and notifications.
3. **Separate pseudonym or mapping table.** Rejected: the account id already is a stable pseudonym once the row
   holds no personal values; a mapping table would add a means of re-identification without benefit.
4. **Full anonymisation (removing the id from every reference).** Rejected: amounts to alternative 2 and loses the
   traceability the audit log and the statistics need.
5. **Grace period before removal.** Rejected by D6: removal is immediate.

## Amendment (December 2026, #2464): references in plugin tables

ADR 057 moves the ED visit plugin into its own package, so the application must not name the plugin's tables. Until
now `PersonalDataCatalog::REFERENCES` listed every foreign key to `user`, the five in tables of the ED visit plugin
included (`encounter_match`, `encounter_match_carry_over_item`, `encounter_match_carry_over_validation_item`,
`encounter_validation_item`, `encounter_validation_sample`).

- **Hook.** A plugin lists the foreign keys to `user` in its own tables through
  `PersonalDataReferenceProviderInterface` (`App\Shared\Application\PersonalData`), as `table.column` => kind of
  record. `PersonalDataReferences` combines them with the core references of the catalog. The overview (#1576) and
  `PersonalDataCatalogTest` use the combined list, so a plugin reference without an entry fails the test as before,
  and the overview reads no table of a plugin that is not installed.
  *Amended 2026-12-22 (#2888): plugins declare these references as person columns of
  `PluginBundleInterface::dataTables()`, which replaces `PersonalDataReferenceProviderInterface`; the check of missing
  references moved to `app:plugin:status --strict` (#2893).*
- **Existing kinds only.** A plugin uses a kind of record the catalog already has. A duplicate or an unknown kind
  fails when the list is read. Kinds of their own, with their own texts, are not possible yet.
- **What the removal does.** The hook only lists references; it does not change the account removal. A plugin whose
  data the removal must delete or clear implements `AccountRemovalParticipantInterface`, as the contexts of the
  application do. The five references of the ED visit plugin are decisions; they stay as the pseudonymous historical
  reference (section 1), so the plugin needs no participant.
- **Inventory.** The rows of the ED visit plugin stay in the [personal data
  inventory](../../04-features/user/personal-data-inventory.md) until the plugin docs move into the plugin (#2464,
  A8); from then on each plugin documents its own references.

Alternatives considered: a hook that also adds kinds and categories (rejected for now: no plugin needs one, and the
texts would have to come from the plugin's translation domain), and leaving the plugin tables in the catalog
(rejected: the application would name tables of a package it does not ship).
