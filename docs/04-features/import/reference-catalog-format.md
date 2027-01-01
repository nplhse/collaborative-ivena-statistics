# Reference catalog package format

**Audience:** Anyone who exports, checks, imports or builds a reference catalog package.

A reference catalog package is one UTF-8 JSON file ([ADR 020](../../02-architecture/decisions/020-portable-reference-catalog.md)). It holds the master data that imports resolve against: states, dispatch areas, departments, specialities, assignments, occasions and infections with their aliases, secondary transports, normalized and raw indications, indication groups and hospitals. How to move it between environments is described in [reference-catalog.md](reference-catalog.md).

A package is a catalog, not a database backup. It holds no users, permissions, allocations, imports or other operational data.

## Structure

```json
{
  "meta": {
    "format": "ivena-reference-catalog",
    "version": 3,
    "exported_at": "2026-10-27T10:00:00+01:00",
    "complete": true,
    "types": ["state", "dispatch-area", "department", "…"],
    "counts": { "state": 1, "dispatch-area": 24, "…": 0 },
    "checksum": { "algorithm": "sha256", "value": "f93f9ca2…" },
    "app_version": "1.4.0",
    "source_environment": "prod",
    "sources": [{ "name": "PZC", "version": "1.3.11", "date": "2025-06-13" }],
    "notes": null
  },
  "states": [{ "id": "9fdd440e-…", "name": "Hessen" }],
  "dispatch_areas": [{ "id": "…", "name": "Kassel", "state": "9fdd440e-…" }],
  "departments": [{
    "id": "…", "name": "Allgemeinchirurgie",
    "aliases": [{ "name": "Allgemeinchir.", "classification": "unambiguous_alias", "source": "synthetic", "note": null, "valid_from": null, "valid_to": null }]
  }],
  "specialities": [{ "id": "…", "name": "Chirurgie", "aliases": [] }],
  "assignments": [{ "id": "…", "name": "RD", "aliases": [] }],
  "occasions": [{ "id": "…", "name": "Häuslicher Einsatz", "aliases": [] }],
  "infections": [{ "id": "…", "name": "MRSA", "aliases": [] }],
  "secondary_transports": [{ "id": "…", "name": "Diagnostik" }],
  "indications_normalized": [{ "id": "…", "code": "322", "name": "Synkope / Kollaps", "note": null }],
  "indications_raw": [{
    "id": "…", "code": "322", "name": "Synkope / Kollaps",
    "review": { "status": "matched", "comment": null, "reviewed_at": "2026-01-01T00:00:00+00:00" },
    "target": "<id of the normalized indication>",
    "first_matched_at": "2026-01-01T00:00:00+00:00"
  }],
  "indication_groups": [{ "id": "…", "name": "Schlaganfall", "members": ["<normalized id>"], "category": "Neurologie / Psychiatrie", "description": null, "sort_order": 6 }],
  "hospitals": [{
    "id": "…", "name": "Katharinen Kassel", "state": "<state id>", "area": "<dispatch area id>",
    "size": "Medium", "beds": 420, "location": "Urban",
    "address": { "street": "Musterweg 1", "postal_code": "34117", "city": "Kassel", "state": "Hessen", "country": "Deutschland" },
    "tier": "Extended",
    "coordinates": { "lat": 51.3127, "lng": 9.4797 }
  }],
  "districts": [{ "id": "…", "ags": "06611", "name": "Kassel", "kind": "Kreisfreie Stadt", "state": "06", "dispatch_area": "<dispatch area id>" }]
}
```

Keys are snake_case. A section that a partial package does not list may be missing or empty.

## Identity and references

- Every row has an `id`: the public id of the row (UUID). It is stable across environments; database ids are not.
- Rows refer to each other by id: dispatch areas to their state, hospitals to state and dispatch area, districts to their dispatch area, raw indications to their `target`, groups to their `members`.
- Names stay in the file for readability and for matching rows that exist with another id.
- Aliases are nested under their department, speciality, assignment, occasion or infection; their identity is the normalized name, unique per alias type.
- Codes and postal codes are strings.

Natural keys, used for duplicates and matching:

| Type | Natural key |
|---|---|
| Dispatch area | state id + normalized name |
| Normalized indication | code + normalized name |
| Raw indication | code + normalized label (same hash as the import) |
| District | AGS |
| Every other type | normalized name |

## Fields

### `meta`

| Field | Rule |
|---|---|
| `format` | `ivena-reference-catalog` |
| `version` | `3`; versions `1` (no districts) and `2` (aliases of departments and specialities only) can still be read, another version is rejected before any other check |
| `exported_at` | ISO 8601 date and time |
| `complete` | `true` exactly when all thirteen types are listed |
| `types` | listed types, at least one, each once: `state`, `dispatch-area`, `district`, `department`, `speciality`, `assignment`, `occasion`, `infection`, `secondary-transport`, `indication-normalized`, `indication-raw`, `indication-group`, `hospital` |
| `counts` | entries per listed type; must match the sections |
| `checksum` | `algorithm` `sha256`, `value` the lowercase SHA-256 over the canonical encoding of all sections (without `meta`), see [Checksum](#checksum) |
| `app_version`, `source_environment` | optional, at most 255 / 64 characters |
| `sources` | optional list of `{name, version, date}` |
| `notes` | optional free text |

### Sections

| Section | Fields |
|---|---|
| `states`, `secondary_transports` | `id`, `name` (required, at most 255 characters) |
| `dispatch_areas` | `id`, `name`, `state` (state id) |
| `departments`, `specialities`, `assignments`, `occasions`, `infections` | `id`, `name`, `aliases` |
| alias | `name`, `classification` (`historical`, `faulty_catalog`, `unambiguous_alias`, `hospital_local`), `source` (at most 64 characters), `note`, `valid_from`, `valid_to` (dates) |
| `indications_normalized` | `id`, `code` (three digits), `name`, `note` |
| `indications_raw` | `id`, `code` (three digits), `name` (may be empty: some source rows carry only a code), `review` (`status`: `unreviewed`, `matched`, `not_matchable`, `ignored`, `needs_review`; `comment`; `reviewed_at`), `target` (normalized id or `null` for an unmapped label), `first_matched_at` |
| `indication_groups` | `id`, `name`, `members` (normalized ids, each once), `category` (at most 120 characters), `description`, `sort_order` |
| `hospitals` | `id`, `name`, `state`, `area`, `size` (`Small`, `Medium`, `Large`), `beds` (positive), `location` (`Urban`, `Mixed`, `Rural`), `tier` (`Basic`, `Extended`, `Full` or `null`), `address` (`street`, `postal_code`, `city`, `state`, `country`), `coordinates` (`lat`, `lng` or `null`) |
| `districts` | `id`, `ags` (five digits), `name`, `kind` (at most 64 characters or `null`), `state` (official two-digit state key, the start of the AGS; not a state id), `dispatch_area` (dispatch area id or `null`) |

Not part of a package: district boundaries, users and actors (`createdBy`, `reviewedBy`; the import sets the importing user), technical timestamps, the `normalized` link of raw indications (the import sets it to `target`), hospital owner and participation.

## Build a package

Reference data is optional. An installation can enter its data in the admin area and never use a package. The project does not provide a catalog with real data.

The easiest start for an own package is an export:

1. Add a few entries in the admin area.
2. Run `php bin/console app:reference:export`. The file has every section and field in the right order.
3. Change the entries in the file. Give each new row a new UUID as `id`. Update `counts`; for a partial package also `types` and `complete`.
4. Calculate the [checksum](#checksum) and write it to `meta.checksum.value`.
5. Run `php bin/console app:reference:validate --source=<file>`, then [import the package](reference-catalog.md#commands).

### Checksum

The canonical encoding is compact JSON (no whitespace between tokens) of all sections without `meta`. Slashes and Unicode characters are not escaped. This command prints the checksum of a file:

```bash
php -r '$p = json_decode(file_get_contents($argv[1]), true); unset($p["meta"]); echo hash("sha256", json_encode($p, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION)), PHP_EOL;' catalog.json
```

The result is only right when the file has the layout of an export:

- All thirteen sections are present, in the order of an export. A section without entries is `[]`.
- Every entry has all fields, in the order of an export. A field without a value is `null`, a list without values is `[]`.
- Coordinates have a decimal point (`51.0`, not `51`).

Whitespace and indentation do not matter. The order of the entries does.

## Validation

A package is checked completely before anything is written, by `app:reference:validate` and by every import:

1. **Format and version.** Another `format` or `version` gives one message with the expected and the found version; the file is not read further.
2. **Structure and types.** The JSON is decoded into typed objects. Every type error and every unknown field is reported.
3. **Field rules.** Required fields, lengths, UUIDs, codes, enums, dates and coordinates.
4. **Package rules.** Listed types match the sections, `counts` and `complete` are right, the checksum matches, ids and natural keys are unique per section, every reference resolves (when the referenced type is in the package), a hospital's dispatch area belongs to its state, a district's AGS starts with its state key, and aliases do not collide with each other or with canonical names.

Every problem is reported with its path in the file, for example `hospitals[3].address.postal_code`. A package that was changed after export fails on the checksum.

## Deterministic output

`app:reference:export` and the synthetic catalog builder write the same bytes for the same content: fixed key order, entries sorted by natural key, name and id, pretty-printed, unescaped UTF-8 and a trailing newline. Two exports of the same database differ only in `exported_at`, so diffs in a private data repository stay readable.

## Related

- [reference-catalog.md](reference-catalog.md): export, import, restore and runbooks
- [reference-catalog-inventory.md](reference-catalog-inventory.md): what is portable and what depends on one installation
- [ADR 020](../../02-architecture/decisions/020-portable-reference-catalog.md)
