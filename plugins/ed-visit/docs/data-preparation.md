# Data preparation: the `ed_visit` contribution

The data preparation tool is part of the encounter core ([data-preparation-tool.md](../../../docs/04-features/encounter/data-preparation-tool.md)). These sections
describe what the ED visit plugin contributes to it.

## MTS catalog

`GET /data-prep/mts-catalog.json` (#1157, [ADR 032](../../../docs/02-architecture/decisions/032-mts-catalog-as-maintained-data.md))
serves the maintained catalog in the tool's catalog format, with the same rules as `latest.json`: public,
stateless, `Access-Control-Allow-Origin: *`, `X-Content-Type-Options: nosniff`, `Cache-Control: public,
max-age=300` and an `ETag`. It only reads the catalog; entries are created by the import, never by this
endpoint.

```json
{
    "format": "encounter-mts-catalog",
    "version": 1,
    "id": "mts-de",
    "diagrams": [{ "code": "thoraxschmerz", "name": "Thoraxschmerz", "englishName": "Chest pain" }],
    "indicators": [{ "code": "heiss", "name": "Heiß", "englishName": null }],
    "aliases": { "diagrams": { "brust_schmerzen": "thoraxschmerz" }, "indicators": {} }
}
```

- `diagrams`, `indicators`: the `curated` entries ordered by code; `name` is the German name. Provisional
  entries are left out: their codes come from hospital exports, nobody has reviewed them yet and the endpoint
  needs no login. The tool lists such codes as new catalog values and writes them as usual. Merged entries are
  not listed; their codes are aliases.
- `aliases`: alias code → code of a curated target, only aliases that resolve (ADR 032).

At start the tool fetches it once (`credentials: 'omit'`, `cache: 'no-store'`, no query) and validates it
(`parseCatalog()`: format, version, codes `^[a-z0-9_]{1,64}$`). Without a valid answer it uses the bundled
copy, `mts-de.json` turned into the same format by the renderer (codes derived from the labels, no English
names, no aliases). A status line under the version says which catalog is in use and how many diagrams,
indicators and aliases it has. The catalog is the one in use when the user presses "Prepare".

## Local map (private, per hospital)

Hospital-specific codes are never part of the public profile, the repository or the server; keep the
real local map next to the key file (for development under the git-ignored `var/demo/`). Each hospital keeps a
JSON file next to the key file and loads it per run (optional):

```json
{
    "format": "encounter-local-map",
    "version": 1,
    "profile": "orbis-mts",
    "hospital": "ZNA Musterklinik",
    "departments": {
        "INN XYZ": "<name of a department of the reference catalog>"
    },
    "stations": {
        "ITS XYZ": "icu",
        "IMC XYZ": "monitoring",
        "S1 XYZ": "ward"
    },
    "dispositions": {
        "<hospital-specific Entlassung text>": { "disposition": "admitted", "careLevel": "ward" }
    }
}
```

| Key | Effect |
|---|---|
| `profile` | optional; a map for another profile is rejected |
| `departments` | source department code (`Stat_Fachrichtung`, else `Med. Fachabteilungskürzel`) → `admitting_department`: the name of a department of the reference catalog as the import resolves it (case-insensitive); 1–64 characters, no `;`, `"`, control characters or surrounding spaces, and nothing the import's content check would take for a person's name (`Word, Word`, a title like `Dr.` or `Herr` before a capitalised word) or a date; such a value would reject the whole file on the server. Since 1.4.0 the tool carries the names the import resolves (`department-names`, as of the download): a loaded map lists entries with another name as a warning in the map status ("Not in the department catalog …") but stays usable; the import still rejects rows with an unknown or ambiguous name, also when the catalog changed after the download |
| `stations` | `Stat_Station` → `care_level` (`ward`, `monitoring`, `icu`, `or`, `unknown`) for `admitted` |
| `dispositions` | additional or overriding `Entlassung` texts → `disposition` and optional `careLevel` (only with `admitted` or `transferred_external`) |

Keys match case-insensitively, with whitespace collapsed. Values that no map knows are written empty
and listed in the tool's report ("Unmapped values"); the report shows them only on screen.

## ORBIS MTS value mapping (profile v1)

| Column | Source values → code |
|---|---|
| `Geschlecht` | `M` → `M`, `W` → `F`, `D` → `X` |
| `Transport` | `Ohne` → `self`, `RTW` → `ambulance`, `KTW` → `patient_transport`, `NAW/NEF/ITW` → `physician_vehicle`, `Anderes` → `other` |
| `Einweisung` | `Ohne` → `self`, `Rettungsdienst` → `ems`, `Notarzt` → `emergency_physician`, `Klinik/Verlegung` → `hospital_transfer`, `Vertragsarzt/Praxis` → `physician`, `KV-Notfallpraxis am Krankenhaus` → `kv_practice`, `Andere` → `other` |
| `Notfallpatient - Elektivpatient` | `Notfallpatient` → `emergency`, `Elektivpatient` → `elective` |
| `Fallstatus` | `ambulant` → `outpatient`, `stationär` → `inpatient`, `vorstationär` → `pre_inpatient`, `nachstationär` → `post_inpatient` |
| `MTS Einstufung`, `MTS Einstufung Zweiteinschätzung` | `rot`, `orange`, `gelb`, `grün`, `blau` → `red`, `orange`, `yellow`, `green`, `blue` (`mts_category`, `retriage_category`) |
| `MTS Diagramm`, `ZweiteinschaetzungDiagramm` | `mts_diagram`, `retriage_diagram` (catalog) |
| `Indikator`, `ZweiteinschaetzungIndikator` | `mts_indicator`, `retriage_indicator` (catalog, `-- keine --` → empty) |
| `Zweiteinschätzung` (twice), `spätester Arztkontakt Zweiteinschätzung` | dropped (meaning unknown, empty in the analysed export); `retriage_at` stays empty |
| `BegruendungHerabtriagierung` | dropped (free text) |

`Entlassung` → `disposition` / `care_level`:

| Text | Disposition | Care level |
|---|---|---|
| `Entlassung nach Hause` | `home` | |
| `Entlassung zu weiterbehandelnden Arzt` | `to_physician` | |
| `Weiterleitung an KV-Notdienstpraxis` | `kv_practice` | |
| `Entlassung gegen ärztlichen Rat` | `against_advice` | |
| `Behandlung durch Pat. abgebrochen` | `left_before_completion` | |
| `Verlegung intern: Normalstation` / `Überwachung` / `OP / Intervention` | `admitted` | `ward` / `monitoring` / `or`, overridden by the station map (for example ITS → `icu`) |
| `Verlegung extern: Normalstation` / `Überwachung` / `OP / Intervention` | `transferred_external` | `ward` / `monitoring` / `or` |
| `Verstorben` | `died` | |
| `Sonstiges` | `other` | |

`icu` only comes from the private station map; the public profile contains no station codes.

| Column | Source values → code |
|---|---|
| `Isolation`, `Infektiös` | `Gastroenteritis`, `Clostridien`, `COVID-19` / `COVID-19 Positiv`, `Multiresistente Erreger`, `MRSA`, `ESBL`, `Pseudomonaden`, `TBC`, `Sonstiges / Kommentar` → `gastroenteritis`, `clostridioides`, `covid19`, `mdro`, `mrsa`, `esbl`, `pseudomonas`, `tb`, `other` |
