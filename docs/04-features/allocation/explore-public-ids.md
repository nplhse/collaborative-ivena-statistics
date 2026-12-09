# Explore public IDs

`public_id` UUID v4 (RFC 4122) columns identify explore detail resources in URLs.

## Covered tables

- Existing detail resources: `hospital`, `allocation`, `mci_case`, `secondary_transport`, `indication_raw`
- Catalog reference tables: `indication_normalized`, `indication_group`, `assignment`, `department`, `speciality`, `occasion`, `infection`, `state`, `dispatch_area`

Since migration `Version20261026215253` the twelve reference tables (all of the above except `allocation` and `mci_case`) require `public_id` (ADR 020). Users have no public ID since v0.4-beta (#1424).

New rows created via import or ORM receive `public_id` immediately via `HasPublicId` `PrePersist`. Rows that existed before the columns were added got their IDs once with `app:explore:backfill-public-ids` during the v0.2-beta upgrade; the command and `bin/backfill-public-ids-until-done` were removed in v0.4-beta (#953).

## Security note

UUID v4 improves opacity versus integer IDs but does not replace authentication and rate limiting. Treat `public_id` as an opaque handle, not a secret.

## Follow-up (separate PR)

Now that every environment has been backfilled, a follow-up migration should:

- Set `public_id` to `NOT NULL` on all five tables
- Replace partial unique indexes with full unique indexes

This step is intentionally deferred from the initial rollout so alpha can run backfill and validate UUID routing before locking the schema.
