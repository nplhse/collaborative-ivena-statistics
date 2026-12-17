# Transactional mail

Registration verification, the notice after a registration attempt with an existing address (#936), password reset and login links are sent through a central mail layer ([`TransactionalMailer`](../../src/Shared/Infrastructure/Mail/TransactionalMailer.php)).

A **participation welcome email** is sent when an administrator first grants `ROLE_PARTICIPANT` (signed grant link or EasyAdmin user form). Re-saving an already active participant does not send it again. The mail uses the user's username for the greeting, links back to the dashboard, and lists a few next steps based on whether the user owns hospitals.

Related: [../06-reference/configuration.md](../06-reference/configuration.md), [messenger-workers.md](messenger-workers.md), [deployment.md](deployment.md)

## Required environment variables

| Variable | Example | Notes |
|----------|---------|-------|
| `MAILER_DSN` | `smtp://user:pass@smtp.example.com:587` | **Required in production.** Without a real DSN, no mail leaves the server. |
| `MAILER_FROM` | `no-reply@your-domain.example` | Sender address on all transactional mail. |
| `DEFAULT_URI` | `https://your-username.uberspace.de` | **Required in production.** Base URL for password-reset links and assets in mail. |

The **display name** in the From header comes from `app.title` in [`config/packages/app.yaml`](../../config/packages/app.yaml). Set optional **`APP_TITLE`** to override per environment. The short brand label remains `app.short_title` (`COIS` by default).

## Configuring `DEFAULT_URI`

In production, transactional mail is rendered by the **Messenger worker**, not during a browser request. Symfony cannot infer your public hostname automatically — set **`DEFAULT_URI`** to the same address users type in the browser. `DEFAULT_URI` sets `framework.router.default_uri` in every environment, so development and the demo use it as well. Until v0.4 the variable was called `APP_URL` ([upgrading](upgrading.md), #2685).

| Do | Don't |
|----|--------|
| `https://your-username.uberspace.de` | `http://localhost` |
| `https://statistics.example.org` | `https://example.org/app/` (no path suffix) |
| Scheme `https://` in production | Trailing slash |

**Keep it in sync with Deployer:** the value should match `web_url` in `hosts.yaml`:

```yaml
web_url: https://your-username.uberspace.de
```

```env
# shared/.env.local on the server
DEFAULT_URI=https://your-username.uberspace.de
```

After saving, clear the prod cache and restart the Messenger worker from the current release ([paths on the server](deployment.md#paths-on-the-server)):

```bash
cd <deploy_path>/current
php bin/console cache:clear --env=prod
systemctl --user restart messenger
```

**Verify `DEFAULT_URI` is active:**

```bash
cd <deploy_path>/current
php bin/console debug:config framework router --env=prod | grep default_uri
```

**Smoke-test mail content:**

1. Request a password reset for a verified user.
2. Confirm the reset link starts with `https://your-username.uberspace.de/reset-password/...`.
3. Confirm the "Zur Seite" link in the header points to `https://your-username.uberspace.de/` (emails load no images since #1991).

## Optional environment variables

| Variable | Purpose |
|----------|---------|
| `MAILER_REPLY_TO` | Reply-to address on all transactional mail |

## Admin notifications (role-based recipients)

New registrations, failed imports and feedback reach administrators through the notification system ([notifications](../04-features/notification/README.md#notification-types)): in the inbox and, by default, by email. `FEEDBACK_ADMIN_EMAIL` is **no longer used**.

| Type | Recipients |
|------|------------|
| `admin.user_registered`, `admin.import_failed`, `admin.feedback_received` | users with `ROLE_ADMIN` |

Additional requirements: account enabled, email verified, non-empty email address. Each admin chooses per type on the settings page *Notifications* whether to get it by email, in the web inbox, both or not at all. (The former roles *Receives notifications* / *Receives Feedback* were replaced by these settings; admins without them were migrated with the types switched off.)

If no matching user exists, the registration, import or feedback is still stored but nobody is notified.

## Async delivery in production

In `prod`, Symfony Mailer dispatches `SendEmailMessage` to the **`async_mail`** queue (rate-limited, with exponential backoff). In `dev`, mail is sent synchronously.

Requirements:

1. **`MESSENGER_TRANSPORT_DSN`** must be configured.
2. The **Messenger worker** must be running — see [messenger-workers.md](messenger-workers.md).

## DNS and deliverability

Configure SPF, DKIM, and DMARC for the domain used in `MAILER_FROM`.

## Post-deploy mail checklist

1. Set `MAILER_DSN`, `MAILER_FROM`, and `DEFAULT_URI` in server `.env.local`.
2. Confirm the Messenger worker is active.
3. Make sure at least one verified admin has *Feedback received* → E-Mail ticked under Settings → Notifications.
4. Smoke-test: register a user, request a password reset, grant participant access, submit feedback.
5. If mail does not arrive, check `messenger:stats`, `messenger:failed:show`, and `journalctl --user -u messenger -f`.

Feedback admin notifications include a short, URL-stripped message preview (max 250 characters) and a link to the full entry in EasyAdmin — the full user text is not put in outbound SMTP payloads.

## Troubleshooting

| Symptom | Likely cause |
|---------|----------------|
| No verification / reset / notification mail | `MAILER_DSN` missing or worker not consuming `async_mail` (notification mails also need `async_priority_low`) |
| Reset link or mail images use `http://localhost` | `DEFAULT_URI` unset or wrong; restart worker after change |
| Feedback saved but no admin email | No verified admin, or the admins switched the feedback email off in their notification settings |
| Mail in spam | SPF/DKIM/DMARC or `MAILER_FROM` not aligned with SMTP provider |
| `554 5.7.1 Spam message rejected` (or other SMTP 5xx) | Permanent rejection by the MTA (often spammy user content in outbound mail). Message goes to the `failed` transport **without** the usual 5 retries. Do **not** blindly retry; inspect content, delete the failed message, and fix the source (e.g. feedback spam). |

More symptoms: [troubleshooting.md](troubleshooting.md)
