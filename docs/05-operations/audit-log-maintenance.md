# Audit log maintenance

The audit log (`audit_log`) records meaningful application activity: manual user changes, administrative actions, permission changes, and security-relevant data modifications.

Import-generated bulk data should not flood the audit log. Allocation imports create many related entities per CSV row; only import lifecycle events (status changes, run intents) remain audit-relevant.

## Background (issue #288)

Doctrine entities marked with `#[Audited]` are tracked by `AuditingDoctrineSubscriber` on every flush. During allocation import, `ImportAllocationsMessageHandler` suppresses per-row audit entries for bulk entities via `ImportRunSuppressedAuditClasses` and `AuditContext::pushSuppressedEntityAudit()`.

Suppressed entity classes during import:

- `Allocation`
- `Assessment`
- `IndicationRaw`
- `ImportReject`
- `MciCase`

The `Import` entity itself is still audited (for example `import.run.started` and `import.run.finished` intents).

Before the fix, valid ABCD assessment columns created `Assessment` records that were audited even though allocations were suppressed. Placeholder ABCD values (`A-`, `B-`, …) never created assessments and therefore never created assessment audit noise.

## Preventive behaviour (current)

New imports no longer write `Assessment` `create` entries to `audit_log`. Manual assessment changes outside the import handler (for example via admin UI) remain auditable.

## Historical noise

Import-generated `Assessment` `create` entries written before the fix were removed once with
`app:audit:purge-import-assessments` during the v0.2-beta upgrade; the command was removed in v0.4-beta (#953).

## Verification

Run a new import with valid ABCD columns and confirm no new `Assessment` `create` audit entries appear.

## Related documentation

- Fields, producers and correlation: [audit-log.md](audit-log.md)
- Import pipeline and audit suppression: [../04-features/import/import-pipeline.md](../04-features/import/import-pipeline.md)
- CLI reference: [../06-reference/console-commands.md](../06-reference/console-commands.md)
- Troubleshooting: [troubleshooting.md](troubleshooting.md)
