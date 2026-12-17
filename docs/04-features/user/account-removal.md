# Account removal

Removing an account pseudonymises it in place ([ADR 052](../../02-architecture/decisions/052-account-removal-by-pseudonymisation-in-place.md),
#553). The row and its id stay as the pseudonymous reference of the account's records; every personal value goes, and
what other contexts store about the account is deleted or cleared. The
[personal data inventory](personal-data-inventory.md) lists every place.

## Who removes an account

| Where | Who | Confirmation |
|-------|-----|--------------|
| Admin → Users → user detail → *Remove account* (`/admin/users/account-removal/{id}`) | administrators, for other accounts | typing the account's username |
| Account settings → My account → *Delete account* (`/settings/account/delete`, #1575) | the person, signed in recently ([re-authentication](authentication.md#re-authentication)) | current password, a code of the second factor when it is on (app or backup code), typing the username |

Refused, with nothing changed, for the owner of a hospital (the ownership is transferred first) and for the last
administrator: an administrator account is only removed while another administrator remains who can sign in
(enabled, verified, not removed; disabled administrators do not count, #2505). Administrators remove their own account in the account settings, not in the admin.

In the account settings the page lists what is removed and what stays, and shows no form when the removal is refused.
Wrong values are reported per field; five attempts per account within 15 minutes (`account_deletion_attempt`) are
allowed. The removal of a hospital's data asks for the password and code the same way and counts towards the same
limit (`CurrentCredentialCheck`, #2515, [hospital-data-removal.md](../../05-operations/hospital-data-removal.md)).
A backup code given together with the right password is used up and stored at once, as at the sign-in (#2528), even
when another field (the typed name) is wrong; with a wrong password it stays. After the removal the session and the remember-me cookie end and the person lands on the start page. The
audit entry of a self-removal has the account itself as actor and stores no IP address or user agent.

## What happens

1. Every [account removal participant](../../02-architecture/extension-points.md#account-removal-participants) removes
   or clears its context's data, in one transaction.
   The last participant (step `audit`) removes IP address and user agent from every audit entry the account caused,
   so it also covers the entries another participant writes, for example when an open data request is withdrawn.
2. The account row is pseudonymised (`User::pseudonymise()`): username `deleted-<id>`, e-mail address
   `deleted-<id>@deleted.invalid`, no display name, locale, roles, two-factor data or usable password; disabled;
   `deleted_at` set. Sessions, remember-me cookies and login links stop working with the changed username, password
   and address.
3. One audit entry `user.account_removed` records trigger, routine version, outcome and the rows per step, without
   any removed value ([audit-log.md](../../05-operations/audit-log.md)).

When a step fails, everything is rolled back, the account stays as it was, and the failed attempt is recorded with
the failed step. Files are removed only after the commit: the export archives of the data requests the
removal withdraws stay in place when it rolls back (#2504). Removing an account that is already removed changes nothing and records nothing.

The removal cannot be undone.

## How a removed account appears

| Where | Shown |
|-------|-------|
| Frontend: names, avatars, profile links (`user_display_name()`, `users.link`, `users.label`, `UserAvatar`) | "Deleted user" / "Gelöschter Benutzer", neutral avatar, no link, no username or id |
| Profile `/explore/user/deleted-<id>` | 404 |
| User directory, grant selectors, notification and reminder recipients, Board members | left out (`deleted_at IS NULL`; the account is also disabled and has no roles) |
| Admin user list | hidden; the filter *Removed account* lists them as `deleted-<id>` |
| Admin user detail | shown with its id; *Edit* is not offered and `/edit` answers 403 |
| Audit timeline | "Deleted user #<id>" |

`User::isRemovedUsername()` (Twig: `is_removed_user()`) recognises a removed account by its username `deleted-<id>`.
Registration and the admin refuse usernames that start with `deleted-` (`validation.username.reserved`), so the
pattern only matches removed accounts.

Forms with free text that others read (data extract requests and their comments, hospital assignment requests) ask
not to enter phone numbers, private e-mail addresses or other contact details that are not needed (ADR 052,
section 6).

## Redacting comments on request

Comments stay when an account is removed. On a justified request an administrator redacts personal details from a
single comment (ADR 052, section 6):

| Comment | Where |
|---------|-------|
| Blog comment | Admin → Blog → Comments → comment detail → *Redact* (`/admin/blog-comments/redaction/{id}`) |
| Comment on a data extract request | request page → *Redact* on the comment, administrators only (`/requests/data/{publicId}/comments/{id}/redact`) |

The administrator edits the text and picks a reason category; there is no free-text reason. `AuditedTextRedactor`
writes the change with the field-level audit suppressed, sets the text to `null` in the earlier audit entries of the
comment and records one `comment.redacted` entry ([audit-log.md](../../05-operations/audit-log.md)). For blog comments
the excerpt in the author's "comment created" activity follows the redacted text. The comment shows "Redacted by an
administrator."; the admin detail page shows the time.

## Hard delete only without history

The hard delete (admin *Delete* on the user detail and edit page, `app:user:delete`) is for registrations without
history, such as spam accounts (ADR 052, section 7). `AccountHistoryQuery` reads every foreign key to `user` from the
database and counts the rows that refer to the account; only the account's own settings and personal state
(`AccountHistoryQuery::PERSONAL_STATE`: preferences, inbox, onboarding, favourites, reactions, help votes, cookie
consents, reset requests, activity, import milestones) and the acceptance of the terms of use do not count. The upload
authority and the initiator of an import batch run (an id in JSON) count. A new table with a foreign key to `user`
counts as history until it is added to the list. The admin list offers no *Delete*, because the check needs one
account. The foreign keys with `ON DELETE SET NULL` stay as a safety net.

Both paths call `AdministrativeUserService::delete()` (#2501). In one transaction it runs every
`AccountRemovalParticipantInterface` like the removal, then deletes the row. A hard delete therefore clears the same
personal values outside the account row as the pseudonymisation: the personal fields in the audit `changes` about the
account (the registration entry included), cookie consents and their audit `changes`, failed sign-ins with the
username or e-mail, tracked requests with the account's analytics key, the username in impersonation entries and in
other people's notifications. The deletion is recorded as `user.cli.deleted` or `user.admin.deleted` with `source`
and `user_id`, never with the username. It records no `user.account_removed` entry and no step counts. What stays is
listed in the [personal data inventory](personal-data-inventory.md#after-a-hard-delete).

## Notifications and reminder dispatches

Notifications about an account store its id (`NotificationRequest::SUBJECT_USER_ID`); `NotificationSubjectResolver`
fills `username` when the inbox, a toast or an e-mail reads them, with the current name or "Deleted user". Reminder
dispatches keep the owner's account id (`recipient_id`). Neither copies a name or an address any more (ADR 052,
section 10).
