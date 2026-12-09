# Account removal

Removing an account pseudonymises it in place ([ADR 052](../../02-architecture/decisions/052-account-removal-by-pseudonymisation-in-place.md),
#553). The row and its id stay as the pseudonymous reference of the account's records; every personal value goes, and
what other contexts store about the account is deleted or cleared. The
[personal data inventory](personal-data-inventory.md) lists every place.

## Who removes an account

| Where | Who | Confirmation |
|-------|-----|--------------|
| Admin → Users → user detail → *Remove account* (`/admin/users/account-removal/{id}`) | administrators, for other accounts | typing the account's username |
| Account settings (#1575, planned) | the person | password, second factor when enabled, username |

Refused, with nothing changed, for the owner of a hospital (the ownership is transferred first) and for the last
administrator. Administrators remove their own account in the account settings, not in the admin.

## What happens

1. Every [account removal participant](../../02-architecture/extension-points.md#account-removal-participants) removes
   or clears its context's data, in one transaction.
2. The account row is pseudonymised (`User::pseudonymise()`): username `deleted-<id>`, e-mail address
   `deleted-<id>@deleted.invalid`, no display name, locale, roles, two-factor data or usable password; disabled;
   `deleted_at` set. Sessions, remember-me cookies and login links stop working with the changed username, password
   and address.
3. One audit entry `user.account_removed` records trigger, routine version, outcome and the rows per step, without
   any removed value ([audit-log.md](../../05-operations/audit-log.md)).

When a step fails, everything is rolled back, the account stays as it was, and the failed attempt is recorded with
the failed step. Removing an account that is already removed changes nothing and records nothing.

The removal cannot be undone.

## Not yet in this step

- Lists, selectors and profile pages that still show removed accounts, and the label "Deleted user" for references
  (#553, next step).
- Hard delete only for accounts without history (#553).
- Notifications and reminder dispatches that reference the account instead of copying its username and address
  (#553, ADR 052 section 10).
