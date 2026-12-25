# Authentication

**Audience:** Developers changing sign-in, login links, sessions or account security.

Roles and hospital permissions are described in the [permission model](../../02-architecture/permission-model.md).
This page covers how users prove who they are.

## Sign-in identifiers

Users sign in on `/login` with their **username or email address** and their password (#1355).

- `LoginFormAuthenticator` treats an identifier containing `@` as an email. Usernames cannot contain `@`
  (`UserUsernameConstraints::PATTERN`), so the two never collide. The email is looked up in lower case;
  `User::setEmail()` stores emails lower-cased and trimmed.
- A found email is replaced by the account's username before the `UserBadge` is built. The user identifier
  (`User::getUserIdentifier()`) is always the username: sessions, remember-me cookies and `switch_user` use it.
  An unknown email stays as entered and fails like an unknown username.
- Username logins are matched exactly by the entity provider (`property: username`).
- From version 1.0 (#1356), the login field accepts email addresses only. The internal identifier stays the username, so
  sessions, remember-me cookies and login links survive the switch. Until then, the login page, the account settings and
  the participation welcome mail announce the switch (`message.login.email_switch_hint` under the login field,
  `message.login.email_switch_notice` elsewhere). Administrators can find accounts without a verified email with the
  "Email verified" filter in the user list.

## Settings: Sign-in & security

"Sign-in & security" (`/settings/security`, #1508) is an area of the user settings with three pages below it: the
password (`/settings/password`), the login link (`/settings/login-link`, not for administrators) and two-factor
authentication (`/settings/two-factor`, where it is available). Its own page lists the three with their status (on /
off, "recommended" for two-factor authentication) and links to each page. `SettingsNavigationExtension` defines the
area and its sub-items for the overview tiles and the settings navigation.

## Login link

Users can sign in with a one-time link sent by email instead of their password (#1355). Every account keeps its
password; the [re-authentication](#re-authentication) always asks for it.

- **Opt-in:** `User::$loginLinkEnabled` (column `login_link_enabled`, default off), switched on its own settings page
  below "Sign-in & security" (`GET /settings/login-link`, #1508; `POST /settings/login-link`, needs
  `IS_AUTHENTICATED_RECENTLY`). The page shows the status prominently (badge and status row) and recommends two-factor
  authentication
  ([below](#two-factor-authentication)) next to the switch, without requiring it, when it is available. Administrators do not get the option and cannot use a link:
  `User::isLoginLinkAllowed()` is false for `ROLE_ADMIN`.
- **Request:** `/login/link` (own page) and the second button of the login form ("Send me a sign-in link", posts
  `login[username]` to the same route without a password). Username or email are accepted, with the same rule as the
  password login. A mail goes only to enabled, verified, opted-in non-admin accounts, always to the stored address
  (`LoginLinkAccounts::recipient()`).
  Every request ends on `/login/link/sent` with the same text, so the form reveals nothing about accounts.
- **Rate limits:** `login_link_request` (5 per 15 minutes per IP) and `login_link_request_identifier` (3 per 15
  minutes per entered identifier, hashed). Exceeding one sends nothing and logs `security.login_link.rate_limited`
  with keyed hashes of the lower-cased identifier and of the client IP (`KeyedHash`, #2017, #2016).
- **Link:** Symfony's `login_link` in the `main` firewall: `lifetime: 900` (15 minutes,
  `LoginLinkController::LIFETIME_MINUTES` for the texts), `max_uses: 1` (used links in `cache.app`),
  `signature_properties: [email, password, loginLinkAllowed]`. Changing the email or the password, switching the
  opt-in off or becoming an administrator invalidates open links. The URL carries the username, never the email.
- **Confirmation page:** the link opens `/login/link/check` (GET), which shows a "Sign in" button. It offers no
  remember-me: users who sign in by link can request a new one. For a valid link it also shows the avatar, display name
  and username (`UserAvatar` with `revealDisplayName`): `LoginLinkAccounts::ofValidLink()` checks the link with the same
  signature without using it up, and whoever holds a valid link can sign in anyway. Invalid or expired links show only the username from the URL. Only
  the POST signs in (`check_post_only`), so mail scanners that open links in advance cannot use them up.
  `LoginLinkConsentListener` requires a cookie-consent decision before the link is consumed. Invalid, used or expired
  links lead back to the login page with an error.
- **Mail:** `@User/security/login_link_email.html.twig` through `TransactionalMailer::sendLoginLinkEmail()` and the
  `async_mail` transport. The mail worker must run, otherwise links expire before they arrive.

## Two-factor authentication

Users can protect their account with a six-digit code from an authenticator app (#1357,
[ADR 040](../../02-architecture/decisions/040-two-factor-authentication.md)). It is optional for everyone.

- **Bundle:** `scheb/2fa-bundle` with TOTP and backup codes (`config/packages/scheb_2fa.yaml`, `two_factor` in the
  `main` firewall). After the password or the login link, an account with two-factor authentication gets a two-factor
  token and can only reach `/2fa` (code form, `@User/security/two_factor.html.twig`), `/2fa/check` and `/logout` until
  the code is entered.
- **Not asked** for remember-me sessions (the cookie is set only after the code) and when an administrator
  impersonates a user. A [re-authentication](#re-authentication) is a password sign-in and always asks for the code
  again (#2455).
- **Wrong codes** are limited per account by `two_factor_code` (5 per 15 minutes, sliding window,
  `TwoFactorFailureThrottlingListener`, #1691): every code on `/2fa/check` takes a token before it is checked, and
  only an accepted code resets the limit. A password login or a login link does not, and a new IP or session does
  not help either. They also count towards `login_throttling` ([Throttling](#throttling)) and are logged as
  `security.login.failure` with `InvalidTwoFactorCodeException` (or `TooManyLoginAttemptsAuthenticationException`
  once a limit is reached). Someone who knows the password can therefore block the code form of that account for
  up to 15 minutes; the account owner then waits or uses the same limit after it expires. A code is accepted once
  (`code_reuse_cache`); `leeway: 10` seconds.
- **Setup:** `/settings/two-factor` (needs `IS_AUTHENTICATED_RECENTLY`) shows a QR code and the key; the first code
  switches it on. Several devices scan the same QR code; setting it up again creates a new secret. The pending secret
  stays in the session (encrypted) until the code is confirmed.
- **Backup codes:** ten codes of ten letters (`BackupCodeGenerator`), shown once after switching on or renewing, stored
  as password hashes (`user.backup_code_hashes`). Each works once, on the code form or to confirm an
  [account removal](account-removal.md) or a hospital data removal together with the right password (#2528).
- **Changes** (renew backup codes, switch off) need a current code or a backup code, a CSRF token and stay within
  `two_factor_settings_code` (5 per 15 minutes per user). Audit intents: `user.settings.two_factor_enabled`,
  `user.settings.two_factor_backup_codes_renewed`, `user.settings.two_factor_disabled`.
- **Secret storage:** `user.totp_secret_encrypted`, encrypted with `APP_TWO_FACTOR_KEY` (`TwoFactorSecretCipher`,
  libsodium) and decrypted after loading (`TwoFactorSecretLoader`); the decrypted secret is never serialized into the
  session. The `sodium` extension is optional (#2652): without it two-factor authentication is not offered, stored
  secrets do not decrypt (only backup codes work) and `TwoFactorHealthCheck` reports `missing_sodium`.
- **Recommended** for administrators without two-factor authentication: the settings overview marks the "Sign-in &
  security" tile and its overview page the two-factor row (`TwoFactorRecommendationQuery`). Until #1508 hospital owners
  and users with an import grant were marked too; as they are most of the members, the recommendation is limited to
  administrators for now and the wider group is evaluated later.
- **Obligation for administrators:** `app.security.two_factor.required_for_admins` in `config/packages/app.yaml`
  (default `true` since #1567, forced off in dev, demo and test). When on and the feature is available, `RequireTwoFactorListener` sends
  administrators without it to `/settings/two-factor` on every page load (other requests get a 403) and they cannot
  switch it off. Setup, the re-authentication on the login page, logout, cookie and language choice stay reachable. It also checks
  requests that sign in through the remember-me cookie, and an administrator without it who impersonates a user is
  sent out of the impersonation first (#1689): `/impersonation/end-required` (`ImpersonationEndRequiredController`)
  explains this and shows the button that ends the impersonation, which then leads to the setup (#2572).
- **Reset:** administrators reset it for other accounts on the user's detail page in EasyAdmin (POST with CSRF token,
  `IS_AUTHENTICATED_RECENTLY`); for the last administrator an operator runs `app:user:reset-two-factor <user id>`.
  `TwoFactorReset` switches it off, writes the audit intent `user.two_factor.reset_by_admin` or
  `user.two_factor.reset_by_console` and sends the notification `security.two_factor_reset` with a mandatory email.
- **Availability:** offered only with a valid `APP_TWO_FACTOR_KEY` (64 hex characters) and never in the demo
  (`TwoFactorAvailability`). If accounts use it and the key is missing or wrong, codes fail and only backup codes work;
  the `two_factor` health check reports it ([health-check.md](../../05-operations/health-check.md)).

## Registration

Self-registration on `/register` does not reveal whether an email address already has an account (#936, decision in
the issue). Usernames are public in Explore, so a taken username is still shown as a form error
(`validation.registration.username_taken`, `RegistrationIdentityGuard::isUsernameTaken()`).

- **New address:** the account is created unverified and gets the verification mail; the visitor is sent to
  `/register/check-email`.
- **Address of an existing account** (compared lower-cased): no account is created and the visitor gets the same
  redirect to `/register/check-email`. `ExistingAccountRegistrationNotifier` mails the existing account instead
  (`@User/registration/registration_attempt_email.html.twig`): someone tried to register with this address, its
  username, a link to the password reset and to the login, and the confirmation that nothing was changed. The password is hashed in both cases so the answer time
  stays similar; both mails go through `async_mail`.
- **Flooding:** at most one such mail per account within 24 hours (`registration_attempt_notice`); further attempts
  get the same answer, no mail, and a `security.registration.existing_email_notice_limited` log entry. The
  `register` limit (5 per hour per IP) applies first.
- **Race:** if another registration takes the address between the check and the flush, the unique constraint is
  answered the same way; a taken username shows the username error.
- Blocked email domains (`RegistrationEmailSuppressionPolicy`) are answered with the same redirect and send nothing.
- Accounts created by administrators (EasyAdmin, `app:user:create`) still report a taken username or email
  (`isIdentityTaken()`).

## Email change

A new address entered on `/settings/email` (`IS_AUTHENTICATED_RECENTLY`) does not replace the current one at once
(#2712). A typo must not lock the user out, and the owner of the current address must notice when someone else moves
the account.

- The new address is stored in `User::$pendingEmail`. `email` and `isVerified` stay unchanged, so sign-in (also with
  the email address), password reset and login links keep using the current address. The pending address is never
  looked up for sign-in.
- Two mails go through `async_mail`: the confirmation link to the new address (the registration mail template), and a
  notice to the current address (`@User/email/email_change_notice.html.twig`) with the new address, the hint that the
  change takes effect only after confirmation, and, if this was not the user, to reset the password at once and to
  contact an administrator, with a link to the password reset.
- The link (`/verify/email-change`, `EmailChangeController`) is signed by the VerifyEmail bundle over the account id
  and the pending address, and expires like the registration link. It works without a session. It moves the pending
  address to `email`, clears it and marks the account as verified. A link for an earlier pending address, or after the
  change was cancelled, is refused.
- Another pending change replaces the pending address. Entering the pending address again sends both mails again.
  "Send the link again" on the settings page sends only the confirmation link to the pending address.
- The form and "Send the link again" share one limit (#2786, limiter `email_change`, Symfony's `#[RateLimit]`): 5
  requests per 15 minutes per account. Every sent form counts, also one with an error or the current address. Beyond
  the limit nothing is saved or sent, and the page shows a warning.
  Entering the current address, or "Cancel change" on the settings page, cancels the pending change.
- The new address must not belong to another account: the form checks it when it is entered, and the link checks it
  again. If another account took the address in between, the link changes nothing, keeps the pending address and asks
  for a different one. Unlike the registration (#936), the form names a taken address; only a signed-in user who
  confirmed the password recently can ask.
- Audit intents: `user.settings.email_change_requested` (pending address set or replaced),
  `user.settings.email_change_cancelled` and `user.settings.email_changed` (confirmed through the link). Account removal
  clears the pending address ([personal-data-inventory.md](personal-data-inventory.md)).

## Terms of use acceptance

Registration requires accepting the terms of use (#1564, [ADR 043](../../02-architecture/decisions/043-terms-of-use-version-by-configuration.md)).
`RegistrationController` stores the acceptance as a `TermsAcceptance` row in the same flush as the account:
kind `terms`, the version from `APP_TERMS_VERSION` (empty while none is set), the time, the language of the shown terms
page and the SHA-256 of its published content. The page comes from Content through `TermsDocumentProviderInterface`,
with the same language fallback as the page itself; without a published terms page the hash stays empty.

Rows are only added and are deleted with the account. Admins see the latest acceptance on the user detail page and,
per person with access, on the hospital detail page, together with how many of them accepted the current version.
Accounts created by an administrator or before #1564 have no row.

**Login prompt.** While `APP_TERMS_VERSION` is set, `RequireTermsAcceptanceListener` (request listener, priority 1,
after the firewall) sends signed-in users without a row for that version to `/terms/accept` (`app_terms_accept`). The
page names the version, links the terms page and asks for a checkbox; accepting stores a row and returns to the
page the user asked for. Until then:

- Only the acceptance page, logout, the language and cookie choice and the CMS pages with the keys `terms`, `imprint`
  and `privacy` are reachable. Page loads are redirected; forms and background requests get a 403.
- Administrators who impersonate a user, users in the middle of the two-factor login and stateless routes (media files)
  are not affected. Requests that sign in through the remember-me cookie are checked like those with a session (#1689).
- The terms come before the two-factor obligation: `RequireTwoFactorListener` lets the acceptance page through, so an
  administrator first accepts and then sets up two-factor authentication.
- `TermsAcceptanceStatus` remembers account and accepted version in the session, so the table is read once per
  session and again after the version changes.

**Upload authority** (#1565): the same table holds the confirmation that a person may upload data for a hospital,
kind `upload_authority` with the hospital (deleted with the hospital as well). It is asked in the upload form, once
per hospital and terms version ([import-pipeline.md](../import/import-pipeline.md#who-may-upload)); the hospital
detail page in the admin backend shows it for the owner and for every grant with the import permission. After a new
version, the acceptance page offers an optional second checkbox for the hospitals confirmed under an earlier version
("I am still authorised to upload data for …"); ticking it stores the upload authority for the new version in the same
step, so nobody confirms twice. Without it the upload form asks again before the next upload.

Raising the version asks everyone again at their next request (the variable is read at runtime); editing the terms page does not. The demo and the test
environment have no version; tests of the prompt set one (`TermsAcceptanceAtLoginTest`).

## Account checks

`UserAccountStatusChecker` rejects disabled and unverified accounts before the password is checked, with the same
generic "Invalid credentials." as an unknown account or a wrong password. These refusals also take as long as a wrong
password: `RejectedSignInTimingListener` hashes the presented password once for a disabled, unverified or
[locked](#account-lock) account, as Symfony's `UserNotFoundPasswordCheckListener` does for an unknown username or
address (#2807). The checker also runs on every request of a signed-in user (`user_checker_on_refresh`), so an account
that is disabled or loses its verification is signed out on its next request (#3289). During an impersonation it checks
only whether the impersonated account is enabled. Changing the email in the settings does not touch `isVerified` ([Email change](#email-change)). Sign-in
also requires a cookie-consent decision.

## Throttling

`login_throttling` in `config/packages/security.yaml` allows 5 failed attempts per 15 minutes per IP and identifier
(Symfony's default limiter, which keys on the `UserBadge` identifier). Because emails are resolved to the username
first, a username and the email of the same account share one limit. Unknown identifiers are limited on the raw input.
A successful password login resets this limiter. Wrong two-factor codes count under their own key (since
scheb/2fa-bundle 8.10 a keyed hash of the username per IP, which only an accepted code resets) and also have a
per-account limit across IPs, `two_factor_code` ([Two-factor authentication](#two-factor-authentication)). Codes in
the two-factor settings use `two_factor_settings_code` (5 per 15 minutes per user).

## Account lock

`login_throttling` does not stop many IPs from guessing one account. `AccountLock` (#1762) therefore counts wrong
passwords per account across all IPs in `login_account_failure` (sliding window, 20 per hour). The 20th locks the
account for three hours (`AccountLock::LOCK_DURATION`, column `user.login_locked_until`):

- `AccountLockListener` refuses sign-ins with the password form while the account is locked, before the password is
  checked, with the same "Invalid credentials." as a wrong password, so the form does not reveal the account or the
  lock. The [re-authentication](#re-authentication) is a password sign-in and is refused and counted the same way
  (#2455). Two-factor codes are not affected.
- The [login link](#login-link) is not refused (#2506). It goes only to the stored email address, so whoever uses it
  has access to the mailbox, and a lock that someone else caused cannot keep the owner out. A sign-in with it lifts the
  lock and forgets earlier wrong passwords (`AccountLock::liftAfterLoginLink()`, audit intent
  `user.login.account_unlocked`, log `security.login.account_unlocked` with `by: login_link`); without a lock it only
  resets the counter. Two-factor authentication still asks for the code after the link.
- Only a wrong password for an enabled, verified account counts. Unknown identifiers, CSRF errors, throttling and
  refusals for disabled or unverified accounts do not, and failures during a lock neither extend it nor count.
- The lock ends on its own after three hours, when the owner resets the password (`ResetPasswordController`, audit
  intent `user.password_reset_completed` with `login_lock_lifted`) or signs in with a login link, or when an
  administrator lifts it on the page *Sign-in security* or with `app:user:unlock <user id>` (`AccountLock::unlock()`,
  audit intent `user.login.account_unlocked`, see below).
- What this does not prevent: someone who knows a username can keep its password sign-in locked. The owner then signs
  in with the login link or resets the password. Administrators cannot use the login link, so the password reset is
  their way in.
- Locking writes the audit intent `user.login.account_locked` (`DoctrineAccountLockWriter`), logs `security.login.account_locked` (user id only) and
  tells the owner once per lock with the notification `security.account_locked` (in-app and a mandatory email), which
  points to the password reset and, for accounts that use it, to the login link (parameter `loginLink`).

The lock is **off by default** (`app.security.account_lock.enabled: false` in `config/packages/app.yaml`,
[configuration](../../06-reference/configuration.md)).
Off, wrong passwords are counted the same way, but reaching the threshold only logs
`security.login.account_lock_threshold_reached` (user id only, `security` channel) and starts counting again: nothing is
locked, nobody is told and no audit entry is written. This shows how often such attacks happen before sign-ins are
refused. An existing `login_locked_until` is ignored while the lock is off. The test environment switches it on.

## Sessions and re-authentication

- Remember-me lasts 7 days (cookie `REMEMBERME`, with the demo prefix in the demo environment, ADR 023). Its signature
  covers `password` and `totpEnabledAt`, so changing the password or switching two-factor authentication on, off or
  resetting it ends remembered sessions (#1689).
- Sensitive actions require a recent sign-in, see [Re-authentication](#re-authentication).
- An expired password (`credentialsExpired`) leads to `app_force_change_password` after sign-in. This page does not ask
  for the current password, so it redirects every other account to the regular password page (#3290).
- **Sign-out** is a POST to `/logout` with a CSRF token (#2461): the firewall sets `logout.enable_csrf`, and the route
  `app_logout` takes only POST. The token id `logout` is stateless (`config/packages/csrf.yaml`), so it is checked by
  the `Origin`/`Referer` header or a double-submitted cookie, not by the session, and a page left open longer than its
  session can still sign out. Templates render the form with Symfony's `logout_button()`: the user menu, the
  two-factor code form ("Cancel") and the terms acceptance page. A GET on `/logout` does not sign out; it falls through
  to the CMS page route and answers 404. The EasyAdmin user menu would link the logout with a GET, so it is switched
  off (`DashboardController::configureUserMenu()`); administrators sign out from the application's user menu.
- **Impersonation** is a POST to `/impersonate` (`app_switch_user`) with a CSRF token (#2572): the firewall sets
  `switch_user.path` and `switch_user.enable_csrf`, and the route takes only POST. The `_switch_user` parameter does
  nothing on other paths, so old links with `?_switch_user=` keep the current user. Administrators start it with the
  button on the user's detail page in EasyAdmin (`@Admin/user/impersonate_action.html.twig`, Symfony's
  `impersonation_button()`), for enabled accounts that are not administrators and not their own. The index has no
  impersonation action: its dropdown submits forms by script, without the double-submitted token (see
  [CSRF protection](#csrf-protection)). The user menu ends it with `impersonation_exit_button()`.

## Re-authentication

Sensitive actions require a recent sign-in (#2455). Symfony 8.2 provides this ("sudo mode"); the application uses it
as it is, through the normal login form.

- **Recent** means `IS_AUTHENTICATED_RECENTLY`: the password, or the password and the code, were entered within the
  last two hours (Symfony's default `recent_authentication_lifetime`). Symfony records the time of every proof on the
  security token (`AuthenticationProofsListener`): `LoginFormAuthenticator` states the password
  (`AuthenticationMethodBadge`, `pwd`), scheb/2fa-bundle the code (`otp`). A sign-in by login link states no method;
  Symfony records it as `unspecified`, which counts as recent for two hours as well. A session restored from the
  remember-me cookie is never recent.
- **Asking again:** when such an action is denied, the firewall starts the `re_authentication_entry_point`,
  `LoginFormAuthenticator`. It sends the user to `/login`, which then shows the avatar and display name of the signed-in
  account and below only "Please confirm your password." with the password field. The account comes from the
  session, not from the form. A signed-in session that is not recent sees the same when it opens `/login` on its own; a
  recent one is sent to the start page.
- **Second factor:** the re-authentication is a password sign-in, so an account with two-factor authentication enters a
  code on `/2fa` afterwards. Cancelling the code form signs out.
- **Back to the action:** after the password (and the code) the user returns to the page that asked. Symfony stores
  this page only for GET requests. A form sent with POST returns to the page it was sent from (the `Referer` header,
  only when it names a page of the application), and the user sends the form again; the action is not repeated
  automatically. Without a usable `Referer` the user lands on the start page. This keeps EasyAdmin actions and bulk
  actions working: they return to the list or detail page.
- **Wrong passwords** count like at the sign-in: `login_throttling` and the [account lock](#account-lock) apply.
- **Impersonation:** an impersonation is as recent as the administrator's own sign-in. `SwitchUserSubscriber` copies the
  administrator's proofs to the impersonation token, because Symfony reads them only from the token in use. An
  administrator whose sign-in is older is asked for the password of the impersonated account; ending the impersonation
  and signing in again is the way out.

Two tiers decide which actions ask (#2455):

| Tier | Requirement | Actions |
|---|---|---|
| Strict | `IS_AUTHENTICATED_RECENTLY`; a remember-me session re-authenticates | two-factor settings; change of email and password; login link on and off; deleting the own account; the personal data downloads; hospital access grants and encounter access grants (create, edit, delete); encounter key change; hospital data removal; account removal in the admin area (ADR 052); reset of two-factor authentication in the admin area; deleting imports (single and the delete action of the bulk form); comment redactions (blog and data requests) |
| Everyday | signed in, remember-me is enough | new import upload; reprocessing imports (single and bulk); granting the participant role in the admin area |

The forced password change after sign-in keeps `IS_AUTHENTICATED_FULLY`. The hard delete of spam accounts in the admin
area needs no confirmation, as before.

## CSRF protection

The application uses stateless and session-based CSRF tokens (#2572).

- **Stateless tokens** (`framework.csrf_protection.stateless_token_ids` in `config/packages/csrf.yaml`): `submit`,
  `authenticate`, `login_link_request`, `logout` and `switch_user`. `framework.form.csrf_protection.token_id: submit`
  gives every form type of the application (the autoconfigured ones in `src/`) the id `submit`, so all of them use the
  stateless token, not only sign-in and sign-out. Form types of bundles, such as the EasyAdmin forms, are not
  autoconfigured and keep session tokens. The field holds a fixed placeholder. `SameOriginCsrfTokenManager` accepts
  the request if the `Sec-Fetch-Site` header says `same-origin`, if the `Origin` or `Referer` header names the
  application's own origin, or if the double-submit cookie matches the field. `assets/controllers/csrf-protection_controller.js` sets that cookie: on
  the submit event it replaces the placeholder in the field with a random value and sets a cookie with the same name.
  The script runs for fields with `data-controller="csrf-protection"` (Symfony forms add it, and so do
  `logout_button()` and `impersonation_button()`) and is loaded on the application pages and, through
  `assets/admin-kpi.js`, in the admin area. A request with neither a valid header nor the cookie is rejected, and so is
  a request with a foreign origin.
- **The proof is remembered per session.** Once a request of a session was accepted with the double-submit cookie, the
  token manager rejects later POST requests of that session that come without it. In the browser the sign-in form
  already uses the cookie, so every later form with a stateless token must be sent by a real submit button of a form
  that contains the token field. A form sent with `form.submit()` from a script (it fires no submit event), or a token
  in the action URL, carries only the origin and is rejected. EasyAdmin's `renderAsForm()` actions work like that, so
  they cannot use a stateless token.
- **Session tokens** for everything else: the two-factor code form (`two_factor`, scheb/2fa-bundle), the EasyAdmin
  forms and actions and the tokens that controllers check with
  `isCsrfTokenValid()` (for example `settings_two_factor`, `cookie_consent_banner`, `import_delete_<id>`).
- **`check_header` is off.** It would also check the token in a header that the script adds to Turbo submissions.
  Sign-out and the end of an impersonation are plain submissions (`data-turbo="false"`), and Turbo submissions also
  send the `Origin` header and the cookie, so the header check would add nothing.

## Logging

`LoginFailureSubscriber` logs every failed sign-in as `security.login.failure` to the `security` channel, with a
keyed hash of the lower-cased identifier (`KeyedHash`, purpose `identifier`, #2017), a keyed hash of the client IP
(`client_ip_hash`, `KeyedHash::ofIp()`, #2016), the user agent and the exception class. The raw IP is not logged;
entries of the same address can still be grouped by the hash. Successful sign-ins are not logged. These entries are not sent to Sentry (#1577).

## Failed sign-in counters

Failed sign-ins are also counted in the database (#1487), so operators can see attacks without reading logs.

- **Single failures:** `LoginFailureRecorder` writes one row to `login_failure_event` for every failed sign-in
  (`LoginFailureSubscriber`) and for the account lock (`AccountLock`). The kind is `failure` (wrong credentials, unknown
  identifier and other refusals), `refused` (stopped by `login_throttling` or a locked account before the password was
  checked), `lock_threshold` (threshold reached while the lock is off) or `account_locked`. Identifier (trimmed, lower
  case) and IP are stored only as HMAC-SHA256 with `kernel.secret`: equal values can be counted, but not read back. The
  application can check whether a known username or email matches a hash (affected accounts, below).
  They stay on `APP_SECRET` (not `APP_HASH_KEY`, ADR 048), because they are kept only 30 days.
  The user agent is not stored. A failed write is logged as `security.login.failure_record_failed` and does not change
  the answer of the sign-in.
- **Daily counts:** the scheduler job `login_failure_aggregation` (daily 02:25,
  [messenger-monitoring.md](../../05-operations/messenger-monitoring.md#scheduler-jobs-in-the-run-log)) folds every
  finished Europe/Berlin day into one row of `login_failure_daily`: failures, refused attempts, lock thresholds, locks,
  distinct identifiers and IPs, and the two maxima "IPs per identifier" and "identifiers per IP". Attempts are failures
  plus refused attempts; the distinct counts and maxima look at attempts only. A day without failures gets a row with
  zeros. The job writes yesterday again on every run and catches up days after the last row, at most as far back as
  single failures are kept. The first counted day can be incomplete, from the time of the deployment.
- **Patterns:** a day is flagged when one identifier was tried from at least 10 IPs
  (`LoginFailureDaily::MANY_IPS_PER_IDENTIFIER`) or one IP tried at least 10 identifiers
  (`LoginFailureDaily::MANY_IDENTIFIERS_PER_IP`).
- **Retention:** the same job deletes single failures after 30 days (`LoginFailureDaily::EVENT_RETENTION_DAYS`) and
  daily rows after one year (`LoginFailureDaily::DAILY_RETENTION_DAYS`).
- **Admin view:** the admin dashboard shows a card with the attempts of the finished days of the selected
  [dashboard period](../kpi/kpi-aggregation.md#admin-kpi-row) as bars (30 by default; for all data every stored daily
  row; one bar per day, calendar week or calendar month like the other dashboard charts; a bar is red when one of its
  days is flagged, days without a daily row are not counted), the number of flagged days in it and of
  accounts locked right now (`LoginFailureTrend`, #2656). It links to *System → Sign-in security* (`/admin/operations/sign-in-security`,
  `SignInSecurityController`): whether the lock is on, today's counts read live from the single failures, the accounts
  locked right now with *Lift lock* (POST with CSRF), the daily rows of the last 30, 90 or 365 days (`?period=`) as the
  bars of the dashboard card and as a table with the flagged maxima, and the incidents (below).
  The column *Locks* adds locks and thresholds reached while the lock is off.
- **Incidents (#2861):** `LoginFailureIncidentQuery` groups the single failures by time when the page is opened. An
  incident ends when nothing is recorded for more than 15 minutes (`LoginFailureIncident::GAP_MINUTES`). The page lists
  incidents with at least 5 attempts (`MIN_ATTEMPTS`), a reached lock threshold or a lock, newest first; smaller ones
  are only counted, because most of them are typing errors. An incident is flagged by the thresholds of a day. Nothing
  is stored, so incidents cover only the days for which single failures are kept (30).
- **Affected accounts:** the page of an incident computes the hashes of the current username and email of every account
  and compares them with the stored ones. Accounts that match are listed with their attempts, IPs and lock; other
  identifiers appear only as a number. IPs are numbered in the order in which they appeared, without address or hash. The
  grouping looks only at the time: an account can be listed because its owner mistyped the password during an attack,
  slow attempts more than 15 minutes apart are separate incidents, and a username or email changed since then no longer
  matches. A wrong two-factor code is not told apart from a wrong password.
- **Admin notification:** for every flagged day the job writes, it sends `admin.login_failure_pattern` to the
  administrators (in-app and email; each admin can switch the email off in the settings). The deduplication key is
  the day, and the key is kept 40 days, so a day written again is not announced twice.

## Tests

`tests/User/Functional/Controller/SecurityControllerTest.php` covers username and email login, the generic errors and
the shared throttling; `LoginLinkTest` covers the login link (opt-in, same answer for every request, rate limit,
confirmation page, single use, invalidation, consent); `TwoFactorLoginTest`, `TwoFactorSettingsTest`,
`TwoFactorObligationAndResetTest`, `SignInGatesTest` and `ResetTwoFactorCommandTest` cover the second factor;
`AccountLockTest` (unit: counting, duration, expiry, clearing; functional: the form counts, a locked account is refused, the
password reset lifts the lock) and `AccountLockListenerTest` (which sign-ins are refused and which failures count) cover
the account lock; `LoginFailureDayQueryTest` (SQL of the daily counts), `LoginFailureDailyTest` (patterns, which days a
run writes), `LoginFailureAggregationTest` (one run with retention) and the contract tests of
`LoginFailureRecorderInterface` and `AccountLockWriterInterface` (fakes in `tests/User/Doubles/`) cover the counters; `LoginFailureTrendTest`, `LoginFailureOverviewQueryTest`, `LoginFailureIncidentTest`, `LoginFailureIncidentQueryTest` and `SignInSecurityControllerTest` (Admin) cover the admin view; `RegistrationControllerTest` covers the registration answers for new and existing addresses; `RememberMeLoginTest` covers
sessions; `ReAuthenticationTest` and `LoginFormAuthenticatorTest` cover the re-authentication, `TwoFactorLoginTest` the
code after it. The functional tests of the controllers check the tier of their actions.
