# Personal data inventory

Every place where the platform stores personal data or a reference to an account, and what happens to it when an
account is removed. The rule behind the table is [ADR 052](../../02-architecture/decisions/052-account-removal-by-pseudonymisation-in-place.md)
(decision D6 on #553). The overview of stored data for users (#1576) and the pseudonymisation (#553, #1575) use this
list.

## Overview for users (#1576)

*Settings → Privacy* (`/settings/personal-data`) shows the signed-in person what is stored about the account, by
category, with its purpose, the values worth showing, the number of records per kind (for example blog comments or
imports) and what the account removal does with it. *Overview as JSON* (`/settings/personal-data/download`) exports
the same; *Your texts as JSON* (`/settings/personal-data/texts`) is a separate file with a copy under GDPR Art. 15 of
the texts the person wrote: blog comments, comments on data extract requests, feedback messages and the texts of
hospital assignment requests. A session restored from the remember-me cookie may open the page, but confirms the
password before either download (`IS_AUTHENTICATED_RECENTLY`, #2508,
[re-authentication](authentication.md#re-authentication)). Password hash, two-factor secret and
backup codes are never shown or exported, only whether two-factor authentication is on and how many backup codes are
left.

`PersonalDataCatalog` (`src/User/Application/PersonalData/`) assigns every column of `user` to a category and every
foreign key to `user` to a kind of record (`TYPES`), and each kind to a category (account, sign-in, access, consents,
settings, contributions, decisions, audit). `PersonalDataOverviewQuery` reads the values and counts the records per
kind; a row that refers to the account through several columns of one kind (created and changed by) counts once.
`PersonalDataCatalogTest` compares the catalog with the database: **a new column of `user` fails it** until it is
listed in the catalog and in this inventory, and so does one that is gone. A foreign key to `user` that no reference
lists fails `app:plugin:status --strict` (`PersonalDataReferenceCheck`, #2893). Plugins declare the foreign keys in
their own tables as person columns of their `dataTables()` (#2888); `PersonalDataReferences` adds them to those of the
catalog (ADR 052, amendment of #2464).

This inventory covers the application only. A plugin stores personal data in its own tables, and the application
does not know which plugins are installed. Each plugin therefore keeps its own personal data section in its docs,
with its tables and their treatment on account removal. Because the plugin declares its foreign keys in its
`dataTables()`, users see its records in the overview of stored data once it is installed, with the
name of the plugin (#3266). The JSON file holds them per plugin key in `plugin_records`; `records` is the total. Before installing a
plugin, an operator has to read that section of the plugin to know what it stores.

A plugin that was removed with its data kept no longer declares its tables. The overview then reads the person columns
that the last deploy with the plugin stored, for every table that still exists (#2888), and shows the plugin key, because the
name is no longer known.

Copies outside foreign keys (JSON, hashes) are listed in the tables below and are not counted on the page.

Checked on `develop` at 7c079c8f against the Doctrine mapping and the migrated schema (all foreign keys to `user`,
including tables without an entity; all columns whose name or content can hold personal data) and the security,
session, rate limiter, logging and analytics configuration.

Removing an account is a pseudonymisation, not an anonymisation: the account id and the references to it stay and
are personal data in pseudonymised form (ADR 052, *Terminology*). Only administrators see the id of a removed
account (ADR 052, section 2).

## Treatment

| Code | Meaning on account removal |
|------|----------------------------|
| **A** | cleared in place: the row stays, the personal values are replaced or cleared |
| **D** | deleted |
| **K** | kept; the reference to the account stays and shows "Deleted user" / "Gelöschter Benutzer" |
| **E** | expires on its own within the stated time; not touched |

## The account (`user`)

| Column | Content | Treatment |
|--------|---------|-----------|
| `id` | account id | **K**, stays so that every reference keeps resolving |
| `username` | sign-in name, shown to others | **A** → `deleted-<id>` |
| `email` | sign-in address, mail recipient | **A** → `deleted-<id>@deleted.invalid`: D6 names `deleted-<id>`, but the column is validated as an e-mail address; `.invalid` is reserved and never delivered (RFC 2606). No mail is sent to a removed account |
| `pending_email` | new address entered in the settings (#2712), kept until the link sent to it is opened (then it moves to `email`), the change is cancelled or another address replaces it; it never expires on its own | **A** → `NULL` |
| `display_name` | optional name (#462); the generated avatar uses its initials | **A** → `NULL` (the avatar falls back to the neutral icon; no avatar image is stored) |
| `password` | password hash | **A** → hash of a random value nobody knows |
| `roles` | roles | **A** → `[]` |
| `is_enabled`, `is_verified`, `credentials_expired` | account state | **A** → disabled, not verified |
| `login_link_enabled` | opt-in for login links (#1355) | **A** → `false` |
| `totp_secret_encrypted`, `totp_enabled_at`, `backup_code_hashes` | two-factor authentication (ADR 040) | **A** → cleared |
| `login_locked_until` | account lock after failed sign-ins | **A** → `NULL` |
| `receives_monthly_submission_reminder`, `locale` | preferences | **A** → `false`, `NULL` |
| `created_at` | registration time | **K** (no personal value without the identity) |
| `updated_at` | last change | **A** → time of the removal |
| `deleted_at` *(new)* | marker of a removed account | set to the time of the removal |

Credentials that are not stored in the database end with these changes:

- **Sessions** (native PHP sessions, not indexed by user): the next request of a signed-in session reloads the user,
  the changed username and password end the authentication; `UserAccountStatusChecker` refuses the disabled account.
  The session file itself is not rewritten: it keeps the serialized user (username, e-mail, the encrypted TOTP secret
  and the backup code hashes; the password only as a CRC checksum, `User::__serialize()`) until PHP's session garbage
  collection removes it. **E**: when that happens depends on `session.gc_maxlifetime` and the host's garbage
  collection settings (operators).
- **Remember-me cookies** are signed over `password` and `totpEnabledAt`, **login links** over `email` and `password`:
  both stop working.
- **Rate limiter state** (`cache.app`) keyed by username, e-mail or IP: **E**, at most 24 hours
  (`registration_attempt_notice`), most within 15 minutes to 1 hour. They are not reset on removal.

## Settings and personal state (deleted)

These rows are also what a hard delete may take with an account; every other reference is history and blocks it
(`AccountHistoryQuery::PERSONAL_STATE`, ADR 052 section 7).

| Table | Content | Treatment |
|-------|---------|-----------|
| `reset_password_request` | pending password reset tokens | **D** |
| `data_table_preference` | table settings | **D** |
| `user_notification_preference` | notification channels | **D** |
| `notification`, `notification_recipient_state`, `notification_deduplication` | the person's inbox | **D** |
| `user_onboarding_step`, `user_whats_new_dismissal`, `user_whats_new_item_click` | onboarding progress; opened items of the "What's new for you" card (#2476) | **D** |
| `user_import_milestone` | first-import milestones | **D** |
| `user_activity` | activity projection for the profile (ADR 014), `metadata` | **D** |
| `saved_explorer_view_favorite` | favourites | **D** |
| `reaction` | reactions on posts | **D** (anonymous counts would keep a trace without value) |
| `help_feedback` | "was this helpful" votes | **D** |
| `cookie_consent` (`user_id`, `subject_id`, `preferences`) | cookie choices | **D** for the rows of the account |
| `hospital_access_grant` (`user_id`) | permission grants (ADR 002) | **D**; the audit log keeps who had which grant |
| `encounter_access_grant` (`user_id`) | encounter grants (ADR 028) | **D**; the audit log keeps them |
| `terms_acceptance` (`kind = terms`) | acceptance of the terms of use (ADR 043) | **D** |
| `terms_acceptance` (`kind = upload_authority`, with `hospital_id`) | proof that the person was authorised to upload for the hospital (#1565) | **K**: stays with the removed account as proof for the hospital's uploads, with only account id, hospital, kind, version, time, `locale` and `content_hash` (ADR 052, section 1); retention is an open legal question |

## References in records of others (kept)

These rows describe what the person did for a hospital, the project or the Board. The reference stays and shows
"Deleted user"; the rows hold no further personal value of the person.

| Table | Columns |
|-------|---------|
| `import`, `import_run` | `created_by_id`, `updated_by_id`, `initiated_by_id` |
| `import_batch_run` | `options.initiatedByUserId` (JSON, id only) |
| `generation_run` (no entity; synthetic data, ADR 022, not used in production) | `initiated_by_id` |
| `hospital` | `created_by_id`, `updated_by_id`; `owner_id` never points to a removed account: owners transfer the role first |
| `hospital_data_removal_run` | `requested_by_id`: who started the removal of a hospital's data (#1539) |
| `hospital_access_grant`, `encounter_access_grant` of other people | `created_by_id`, `updated_by_id` |
| `hospital_assignment_request` | `decided_by_id`, `previous_owner_id`; own requests see below |
| master data: `assignment`, `department`, `dispatch_area`, `district`, `indication_group`, `indication_normalized`, `indication_raw` (also `reviewed_by_id`, `first_matched_by_id`), `infection`, `occasion`, `secondary_transport`, `speciality`, `state` | `created_by_id`, `updated_by_id` |
| encounters: `encounter` (`allocation_assigned_by_id`), `encounter_assignment_decision`, `encounter_pending_assignment` (`decided_by_id`), `encounter_import` (`confirmed_by_id`) | decisions stay traceable |
| content: `post`, `post_category`, `post_tag`, `media` (`created_by_id`, `updated_by_id`); `post_comment` (`author_id`, `created_by_id`, `updated_by_id`) | the text of posts and comments stays (D6) |
| statistics: `saved_explorer_view` (`updated_by_id` of views of others) | views the person created are deleted, private and shared alike |
| research (ADR 045): `data_request` (`requester_id`), `data_request_version` (`created_by_id`), `data_request_comment` (`author_id`), `data_request_event` (`actor_id`), `data_request_vote` (`voter_id`), `data_request_round` (`opened_by_id`), `data_request_query_version` (`created_by_id`), `data_request_release` (`recipient_id`, `created_by_id`), `data_request_exclusion` (`member_id`, `recorded_by_id`), `data_request_export_download` (`user_id`) | the Board's decisions stay traceable; active releases to the person end and the person's open requests are withdrawn |
| `feedback` | `submitted_by_id`, `classified_by_id`, `answered_by_id`; values see below |

## Personal values outside the account row (cleared)

| Place | Content | Treatment |
|-------|---------|-----------|
| `audit_log.metadata.clientIp`, `.userAgent` of entries with `actor_id` = the account | request data (#1573) | **A** → keys removed (D6) by the last participant, so entries written during the removal are covered too; after 90 days for everybody by the daily job `audit_connection_data_retention` (D10, #1573) |
| `audit_log.changes` of entries about the account (`entity_class` = `User`, `entity_id` = id) | `username`, `email`, `pendingEmail`, `displayName`, `locale` in clear text (password, TOTP secret and backup codes are already masked) | **A** → old and new values replaced by `null` |
| `audit_log.metadata.impersonatorUsername`, `.targetUsername` (`SwitchUserSubscriber`) | the account's username in impersonation entries | **A** → `null` |
| `audit_log.changes` of `MonthlyReminderDispatch` entries with the old address | `recipientEmail` | **A** → replaced by `null` |
| `audit_log.changes` of `CookieConsent` entries of the account | `subjectId`, `preferences` | **A** → replaced by `null` |
| `audit_log.actor_id` | who acted | **K**, the pseudonymous historical reference (D10, ADR 052 section 8) |
| audit entry `user.account_removed` | proof of the removal: trigger, routine version, outcome | **K**, written by the removal without any cleared value (ADR 052, section 5) |
| `monthly_reminder_dispatch.recipient_id` | the owner the reminder went to (replaced `recipient_email`, ADR 052 section 10) | **K**, pseudonymous account id |
| `notification.parameters.subjectUserId` of other people's notifications (registration, feedback received, hospital assignment requests, ownership transferred, encounter key change) | the account the notification is about | **K**; the name is read when shown and is "Deleted user" after the removal (ADR 052, section 10) |
| `notification.parameters.username` of encounter key changes stored before ADR 052 section 10 | the person's username | **A** → `''`; these rows disappear with the notification retention |
| `feedback.user_agent`, `feedback.guest_email` of feedback the person submitted | request data | **A** → cleared; `page_url`, `route_name` and `context` describe the page and stay the `message` text stays, like comments |
| `feedback.guest_email`, `feedback.user_agent` of guest feedback (no `submitted_by_id`) whose address matches the person's | request data of an entry that is not linked to the account | **K**, on purpose (#2503): only `submitted_by_id` links feedback to an account; matching by address would be a guess and could change entries of other people. On a justified request an administrator redacts the entry by hand |
| `hospital_assignment_request` the person made (`requester_id`, `comment`, `requested_hospital_name`) | own requests | pending: **D**, and the `changes` of their audit entries are emptied (hospital name, explanation, comment); decided: **K**, with comment |
| `analytics_request.analytics_user_key` | HMAC of the account id (only with analytics consent) | **D** for the rows with the account's key; the daily aggregates hold no key. Raw rows expire after 30 days anyway |
| `login_failure_event.identifier_hash` | keyed hash of a tried username or e-mail; administrators see which existing accounts match the hashes of an incident (#2861) | **D** for the hashes of the old username and e-mail; **E** otherwise (job `login_failure_aggregation`) |

## After a hard delete

The hard delete of an account without history (ADR 052, section 7, #2501) runs the same participants as the removal
before it deletes the row, so the places above are treated the same way; the account row itself is deleted instead
of cleared. What stays:

| Place | Content |
|-------|---------|
| `audit_log` entries about the account (`entity_class` = `User`, `entity_id` = the former id): its registration, later changes and the deletion | action, time, actor, the former id and the fields that are not personal (for example `isEnabled`, `roles`); `username`, `email`, `pendingEmail`, `displayName` and `locale` are `null` |
| deletion entry `user.cli.deleted` / `user.admin.deleted` | `intent_metadata` with `source` and `user_id` only |
| rate limiter state, application logs, Sentry | as listed below (**E**) |

The former id resolves to nothing any more, but it is the same number as in the remaining audit entries.

## Outside the database

| Place | Treatment |
|-------|-----------|
| Application logs (`php://stderr` in production, `var/log` locally); Symfony security messages can name a tried username | **E**, after the log retention of the host (operators); not rewritten; at most 90 days |
| Sentry | `send_default_pii: false`; user ids only |
| Mail already sent, mail queued in `messenger_messages` | not recalled; queued mail to the account is no longer created after removal |
| Mail in the failure queue (`messenger_messages`, queue `failed`): a `SendEmailMessage` that ran out of retries, with address and body | **kept until an operator removes or retries it**; there is no retention. `messenger:failed:retry` after a removal still sends to the old address, so operators check the queue with `messenger:failed:show` first and drop such mail with `messenger:failed:remove` ([deployment.md](../../05-operations/deployment.md#operations)) |
| Pending import uploads (`<imports_base_dir>/pending/<user id>/`): files uploaded in the background that were not imported yet, with client file name, MIME type, size and time | not removed with the account; **E**, the hourly job `import_pending_upload_purge` deletes them after at most 24 hours ([import pipeline](../import/import-pipeline.md#background-upload)) |
| Backups (ADR 038) | **E**, after the backup retention (planned: up to 90 days); a restore re-runs no removal |
| Exports that left the platform (data extracts, CSV downloads) | outside the platform's reach |

## Free text in records of others

Names of the person can appear in free text written by others or by the person: blog posts and comments, data
request texts (`data_request_version.recipients`, `description`, comments), feedback messages and answers,
assignment request comments, `allocation.notes` (IVENA free text, #1571). The removal does not search free text;
the content stays as written (D6 keeps posts and comments). On a justified request an administrator redacts
single personal details by hand; the redaction keeps no copy of the removed text in the audit log (ADR 052, section 6).
