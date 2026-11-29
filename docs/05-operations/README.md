# Operations

**Audience:** Operators and maintainers deploying and running the application in production.

**Purpose:** Deployment, workers, mail, backups, observability, and incident diagnosis.

The project recommends [Uberspace](https://uberspace.de/) for hosting, and these docs assume it ([deployment.md](deployment.md)).

## Documents

| Document | Type | Description |
|----------|------|-------------|
| [deployment.md](deployment.md) | Guide | Deployer, prerequisites, deploy flow |
| [upgrading.md](upgrading.md) | Runbook | Configuration changes and one-time commands when upgrading an existing installation |
| [messenger-workers.md](messenger-workers.md) | Guide | systemd worker setup on Uberspace |
| [messenger-monitoring.md](messenger-monitoring.md) | Guide | Messenger page, scheduler job runs, health checks, retention, runbooks |
| [transactional-mail.md](transactional-mail.md) | Guide | Mail transport, `APP_URL`, deliverability |
| [backup-restore.md](backup-restore.md) | Guide | Database and file backups |
| [observability-sentry.md](observability-sentry.md) | Guide | Sentry integration and monitoring |
| [content-security-policy.md](content-security-policy.md) | Guide | CSP report-only, Sentry triage, beta checklist |
| [health-check.md](health-check.md) | Reference | `GET /health` endpoint |
| [troubleshooting.md](troubleshooting.md) | Guide | Symptom → cause → fix; recovering statistics data (rebuild, view refresh, rejects) |
| [audit-log.md](audit-log.md) | Reference | Audit log fields, producers, request correlation, access |
| [audit-log-maintenance.md](audit-log-maintenance.md) | Guide | Audit log maintenance; purge import-generated Assessment entries |
| [admin-entity-coverage.md](admin-entity-coverage.md) | Reference | EasyAdmin entity matrix; user disable vs delete |
| [hospital-geodata.md](hospital-geodata.md) | Guide | Geocode hospital coordinates and fetch destination isochrones |
| [demo-environment.md](demo-environment.md) | Guide | Local offline demo (`APP_ENV=demo`): install, start, safety; internal staging on a server |
| [../04-features/import/repair-indication-corruption.md](../04-features/import/repair-indication-corruption.md) | Runbook | One-time issue 521 repair on production (CSV quotes, stubs, STEMI leftover) |

## Reading order

1. [deployment.md](deployment.md)
2. [upgrading.md](upgrading.md) (before deploying a new release to an existing installation)
3. [messenger-workers.md](messenger-workers.md)
4. [messenger-monitoring.md](messenger-monitoring.md)
5. [backup-restore.md](backup-restore.md)
6. [health-check.md](health-check.md)
7. [troubleshooting.md](troubleshooting.md)
8. [audit-log.md](audit-log.md) (when reading the audit log), [audit-log-maintenance.md](audit-log-maintenance.md) (when cleaning up historical audit noise)
9. [hospital-geodata.md](hospital-geodata.md) (when geocoding hospitals or fetching isochrones for a state)
10. [demo-environment.md](demo-environment.md) (when preparing a presentation)
11. [Indication corruption repair](../04-features/import/repair-indication-corruption.md) (when applying issue 521 on production)

Other role-based paths: [../README.md#reading-paths](../README.md#reading-paths)
