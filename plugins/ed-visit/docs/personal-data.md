# Personal data

**Audience:** Developers and maintainers of the ED visit plugin.

The tables of the ED visit plugin that refer to an account, and what happens to them when an account is removed. The
rules and the codes are those of the application's
[personal data inventory](../../../docs/04-features/user/personal-data-inventory.md#treatment)
([ADR 052](../../../docs/02-architecture/decisions/052-account-removal-by-pseudonymisation-in-place.md)).

The plugin reports these foreign keys through `EdVisitPersonalDataReferences`
(`PersonalDataReferenceProviderInterface`); the overview of stored data for users counts them as encounter
decisions, and `PersonalDataCatalogTest` of the application fails when a foreign key to `user` is missing from it.
A new foreign key to `user` in a table of the plugin is added there and to this page.

## References in records of others (kept)

These rows describe what the person decided for a hospital. The reference stays (**K**) and shows "Deleted user";
the rows hold no further personal value of the person.

| Table | Columns |
|-------|---------|
| `encounter_match` | `decided_by_id`: the match review decision |
| `encounter_match_carry_over_item`, `encounter_match_carry_over_validation_item` | `decided_by_id`: decisions carried over on reprocess ([ADR 050](../../../docs/02-architecture/decisions/050-carry-over-of-match-decisions-on-reprocess.md)) |
| `encounter_validation_item` | `decided_by_id`: the verdict on a validation sample item |
| `encounter_validation_sample` | `created_by_id`: who drew the validation sample |
