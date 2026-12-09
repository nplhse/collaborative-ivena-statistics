# Explore public IDs

`public_id` UUID v4 (RFC 4122) columns identify explore detail resources in URLs.

## Covered tables

- Existing detail resources: `hospital`, `allocation`, `mci_case`, `secondary_transport`, `indication_raw`
- Catalog reference tables: `indication_normalized`, `indication_group`, `assignment`, `department`, `speciality`, `occasion`, `infection`, `state`, `dispatch_area`

Every covered table requires `public_id` and has a unique index on the whole column: the twelve reference tables (all of the above except `allocation` and `mci_case`) since migration `Version20261026215253` (ADR 020), `allocation` and `mci_case` since `Version20261209110531` (v0.4-beta, #2354). The column type is `uuid` since `Version20261127115529`. Users have no public ID since v0.4-beta (#1424).

New rows created via import or ORM receive `public_id` immediately via `HasRequiredPublicId` `PrePersist`; code that inserts rows with DBAL (the synthetic data generator) writes it itself. Rows that existed before the columns were added got their IDs once with `app:explore:backfill-public-ids` during the v0.2-beta upgrade; the command and `bin/backfill-public-ids-until-done` were removed in v0.4-beta (#953).

## Security note

UUID v4 improves opacity versus integer IDs but does not replace authentication and rate limiting. Treat `public_id` as an opaque handle, not a secret.
