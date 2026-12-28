# i18n glossary (German targets)

Authoritative EN↔DE table for UI translations. Domain-specific keys live in context domains (`statistics`, `allocation`, `import`, …); generic UI strings and cross-cutting entity labels in `messages+intl-icu.{en,de}.xlf`. Domain overview: [../03-development/translations.md](../03-development/translations.md).

Used as a reference for manual review and machine-translation drafts (phase 0 of the translation strategy).

**See also:** technical project terms in [glossary.md](glossary.md) · clinical reference data in the reference catalog ([reference-catalog.md](../04-features/import/reference-catalog.md))

---

## How to use this document

1. **Decisions** in the table below are binding (phase 0 complete).
2. Review **suggestions marked with `(?)`** — especially where existing DE translations are inconsistent.
3. This glossary is binding for bulk MT and module-by-module review.
4. New features: add EN and DE keys in the same PR (see [../04-features/statistics/analysis-explorer.md](../04-features/statistics/analysis-explorer.md)).
5. Check progress: `make lint-trans-de` (see [../03-development/testing.md](../03-development/testing.md)).
6. **Domain choice and form conventions:** [../03-development/translations.md](../03-development/translations.md) (sections *Recommended conventions* and *Domain decision matrix*).

---

## Translation rules

| Rule | Description |
|---|---|
| ICU placeholders | Keep `{name}`, `{count}`, `{chart}`, `{dimension}`, `{grain}`, etc. **unchanged** |
| HTML/XML | Do not alter or remove tags in `<target>` |
| Product names | IVENA, Collaborative IVENA Statistics → **do not translate** |
| File formats | CSV, PNG → **do not translate** |
| Abbreviations in data | LST, RD, ZLST, k.A. from reference data → explain in UI labels or follow this glossary |
| Address form | **Sie** (formal) | consistently in UI copy |

### Allocation vs. Zuweisung vs. Fall (core rule)

The entity is **Allocation** everywhere in code; in the UI it is **Zuweisung / Zuweisungen** (decision #1).

| Context | EN (typical) | DE | Note |
|---|---|---|---|
| Singular label (`label.allocation`) | Allocation | **Zuweisung** | replaces former „Verlegung“ |
| Plural in charts/explorer | Allocations | **Zuweisungen** | consistent in UI |
| KPI „cases“ / counters | cases | **Fälle** | decision #2 |
| Technical/projection (code/docs) | allocation(s) | Allocation(en) | technical context only, not UI |
| Allocation to a closed department | Forced allocation | **Notzuweisung** | page `closed-department-assignments` |
| Export | Export allocations | **Zuweisungen exportieren** | see Export section |

**Terminology audit (phase 2):** Existing DE catalogue still has ~41 occurrences of „Verlegung“, „Allocationen“, „Leitstellenbereich“, etc. — clean up before bulk translation.

- In English texts the entity is always "allocation". "Assignment" is used only for the property "assignment type" and for
  other links (Zuordnung), for example a user to a hospital or a record to an encounter. The verb "assigned to a
  department" is fine.
- `label.assignment` → "Assignment type" / **Zuweisungstyp** (decision #8)
- Explorer dimension `assignment` → align with #8

---

## Do not translate

| Term | Reason |
|---|---|
| IVENA | Product name |
| CSV | File format |
| CSV export / PNG export | Format label |
| EasyAdmin | Framework/admin UI |
| Symfony / Doctrine | Technology (admin/docs only) |
| GCS | Medical abbreviation (Glasgow Coma Scale) — optional expansion on first use |
| CPR | common in emergency medicine; alternative „Reanimation“ — see clinical features |
| ECMO / ECLS | established abbreviations |
| ROSC | established abbreviation |

---

## Platform & roles

| EN | DE | Status |
|---|---|---|
| Participant | Teilnehmer:in | role `ROLE_PARTICIPANT`; running text and compounds keep "Teilnehmer" (Teilnehmerrolle) |
| Administrator | Administrator:in | role `ROLE_ADMIN` |
| Board member | Board-Mitglied | role `ROLE_BOARD_MEMBER` |
| User | Benutzer:in | role `ROLE_USER`; running text keeps "Benutzer" |
| Indication reviewer | Prüft Indikationen | role `ROLE_REVIEW_INDICATIONS` |
| Encounter data (beta) | Behandlungsdaten (Beta) | role `ROLE_ENCOUNTER_BETA` |
| Participant onboarding | Onboarding | aligned with [../04-features/onboarding/participant-onboarding.md](../04-features/onboarding/participant-onboarding.md) |
| Import (process) | Import | noun; established in [glossary.md](glossary.md) |
| Requeue | Erneut starten | technical; mostly admin/CLI |
| Reject (import row) | Zurückgewiesene Zeile | — |
| Explore | Erkunden | nav `link.explore` |
| Statistics | Statistik / Statistiken | singular/plural by context |
| Analysis Explorer | Analyse-Explorer | already established |
| Benchmark / Benchmarking | Benchmarking | loanword vs. „Vergleichsanalyse“ |
| Dashboard | Dashboard | common in hospital IT context |
| Settings | Einstellungen | already translated |
| Worklist | Arbeitsliste | indication review |

---

## IVENA data model (Allocation domain)

Entities and filter labels — mostly from existing DE labels in `messages+intl-icu.de.xlf`.

| EN | DE | Note |
|---|---|---|
| Hospital | Krankenhaus | |
| Dispatch area | Leitstelle | |
| State | Bundesland | |
| Department | Abteilung | not „Fachbereich“ or „Fachabteilung“; the column of the IVENA files is `Fachbereich` |
| Speciality | Fachrichtung | not „Fachgebiet“ or „Fachbereich“; the column of the IVENA files is `Fachgebiet` |
| Tier / care level | Versorgungsstufe | `label.tier`, `hospital_tier` |
| Location (hospital) | Standort | urban/rural classification on the hospital |
| Size (hospital) | Größe | KPI: „Größenklasse“ |
| Assignment type | Zuweisungstyp | decision #8; always with "type", never "Assignment" alone |
| Occasion | Anlass | incident context (place/situation) |
| Mission | Einsatz | only the EMS mission itself ("Einsatzort", "Einsatzanlass"), never an allocation |
| Secondary transport | Sekundärtransport | reference: Sekundärverlegung, Kapazitätsengpass |
| Transport type | Transportart | |
| Infection | Infektion | |
| Indication | Indikation | |
| Normalized indication | Indikation (normalisiert) | |
| Raw indication | Indikation (original) | currently partly English „Raw-Indikation“ |
| Secondary indication | Sekundärindikation | |
| Indication group | Indikationsgruppe | `indication_groups` of the reference catalog package |
| MCI case(s) | MANV-Fälle | mass-casualty incident |
| Urgency | Dringlichkeit | |
| SC1 (Emergency care) | SK1 (Notfallversorgung) | `label.urgency.emergency`, short form `label.urgency.code.emergency` |
| SC2 (Inpatient care) | SK2 (Stationäre Versorgung) | `label.urgency.inpatient`, short form `label.urgency.code.inpatient` |
| SC3 (Outpatient care) | SK3 (Ambulante Versorgung) | `label.urgency.outpatient`, short form `label.urgency.code.outpatient` |
| Department was closed | Abteilung war abgemeldet | `field.departmentWasClosed` |
| Age / age group | Alter / Altersgruppe | keep numeric buckets (0–18, …) |
| Gender | Geschlecht | |
| Male / female / other | Männlich / Weiblich / Divers | for `label.gender.*` |

### Assignment types (IVENA values, `assignments` of the reference catalog)

| DE (reference) | UI note |
|---|---|
| Arzt/Arzt | |
| Einweisung | |
| LST | dispatch centre — optional tooltip |
| Notzuweisung | |
| Patient | |
| RD | emergency medical service — optional tooltip |
| ZLST | central dispatch |

---

## Clinical features & resources

Boolean flags and explorer metrics — largely established.

| EN | DE | Note |
|---|---|---|
| Resuscitation room | Schockraum | never "resus", "shock room" or "resuscitation bay"; "Shock" is another feature (`is_shock`); rate: "Resuscitation room rate" / „Schockraumrate“ |
| Resuscitation room requested | Schockraum angefordert | `requires_resus`; the room, not CPR |
| CPR | Reanimation | rate: „Reanimationsrate“ |
| Cath lab | Herzkatheter angefordert | |
| Ventilation / ventilated | Beatmung | |
| Shock | Schock | rate: „Schockrate“ |
| Pregnancy | Schwangerschaft | |
| Work accident | Arbeitsunfall | |
| Infectious / infection | Infektiös / Infektion | |
| With physician | Arztbegleitung | |
| Clinical resources | Klinische Ressourcen | |
| Clinical features | Klinische Merkmale | |
| Clinical care (group) | Klinische Versorgung | |

### ABCD assessment (`label.assessment.*`) — **no DE yet**

IVENA records A to D only (airway, breathing, circulation, disability) and no E, so the assessment is called ABCD.

| EN (category) | DE | Status |
|---|---|---|
| Assessment | Assessment | |
| Airway | Atemweg | |
| Airway — at risk | Atemweg gefährdet | clinical review |
| Airway — critical | Atemweg kritisch | clinical review |
| Airway — free | Atemweg frei | clinical review |
| Airway — intubated | Intubiert | clinical review |
| Breathing | Atmung | |
| Breathing — spontaneous | Spontanatmung | clinical review |
| Breathing — insufficient | Atmung unzureichend | clinical review |
| Breathing — NIV | NIV | non-invasive ventilation |
| Breathing — invasive | Invasive Beatmung | clinical review |
| Breathing — CPAP | CPAP | keep abbreviation |
| Circulation | Kreislauf | |
| Circulation — stable | Kreislauf stabil | clinical review |
| Circulation — unstable | Kreislauf instabil | clinical review |
| Circulation — ongoing CPR | laufende Reanimation | clinical review |
| Disability | Neurologie | ABCD-D |
| GCS below 15 / below 9 | GCS &lt; 15 / GCS &lt; 9 | keep GCS abbreviation |

---

## Statistics & analytics

| EN | DE | Status |
|---|---|---|
| Overview | Übersicht | |
| Key findings | Wesentliches | executive dashboard |
| Case volume | Fallzahl | |
| Cases per day | Fälle pro Tag | |
| Median age | Medianalter | |
| Night share | Nachtanteil | |
| Weekend share | Wochenendanteil | |
| Physician rate | Arztbegleitungsrate | |
| Median transport (time) | Median Transportzeit | |
| Data completeness | Datenvollständigkeit | |
| Distribution | Verteilung | `statistics.distribution.*` |
| Box plot | Box-Plot | already „Box-Plot“ in DE |
| Heatmap | Heatmap | |
| Cross-tab | Kreuztabelle | |
| Scope | Bereich | filter context |
| Period | Zeitraum | |
| Cohort | Kohorte | |
| Hospital cohort | Krankenhauskohorte | location × tier; explorer dimension `hospital_cohort` and `hospital_master_cohort` |
| Comparison cohort | Vergleichskohorte | benchmarking |
| Projection | Projektion | table `allocation_stats_projection` |
| Materialized view | Materialized view | mostly admin/docs |
| Generic analysis | Generische Analyse | |
| Case flow / Geographic flow | **Geografische Flussanalyse** | module `stats.case_flow.*` |
| Centralization | Zentralisierung | case flow KPI |
| Regional share | Regionalanteil | |
| Overregional share | Überregionaler Anteil | |
| Insights | Insights | product name, like Benchmarking |
| Indication dashboard | Indikations-Dashboard | |
| Reports | Berichte | |
| Hospital population | Krankenhaus-Population | partly established |
| Data quality indicator | Datenqualitätsindikator | see [../04-features/statistics/data-quality-indicator.md](../04-features/statistics/data-quality-indicator.md) |
| Coverage | Abdeckung | DQ dimension |
| Data coverage | Datenabdeckung | for which part of a period data exists; states: [design guidelines](../03-development/design-guidelines.md#data-coverage-of-a-period) |
| Available data | Datenbestand | volume per year in the data catalog |
| Temporal data coverage | Zeitliche Datenabdeckung | DQ dimension; not "Vollständigkeit", because it does not show that every case was delivered |
| Representativeness | Repräsentativität | DQ dimension |
| Subgroup (support) | Untergruppen | DQ dimension |
| Traffic light LOW/MEDIUM/HIGH | Niedrig / Mittel / Hoch | decision #13 |

### Data states

Meaning and use: [design guidelines, data states](../03-development/design-guidelines.md#data-states).

| EN | DE | Status |
|---|---|---|
| not available | nicht verfügbar | missing value, shown as `–` |
| not applicable (n/a) | nicht anwendbar (n. a.) | the figure is not defined, for example a share of zero cases |
| hidden | verborgen | single withheld value |
| All values hidden | Alle Werte verborgen | chart that shows nothing but withheld values |
| not shown | nicht angezeigt | legend of withheld heatmap cells |
| incomplete | unvollständig | additional property of a value, not a state |
| No cases or no data for this selection. | Keine Fälle oder keine Daten für diese Auswahl. | empty table or list, `stats.data_state.empty` |

### Explorer — time & aggregation

| EN | DE | Status |
|---|---|---|
| Month / year / weekday / hour | Monat / Jahr / Wochentag / Stunde | established |
| Time grain | Zeiten | |
| Day time bucket | Tageszeit | established |
| Shift bucket | Schicht | established |
| Transport time bucket | Transportzeit-Gruppen | possibly „Transportzeit-Klasse“ |
| Percent of total | Anteil an Gesamt | |
| Prevalence rate | Prävalenzrate | |
| Top 5 / Top 10 | Top 5 / Top 10 | keep as-is |

### Cohort attributes (`hospital.location.*`, `hospital.size.*`, `hospital.tier.*`)

Owned by the `allocation` domain; duplicated in `messages` for default-domain templates. Case Flow uses `stats.case_flow.location.*`, `stats.case_flow.size.*`, `stats.case_flow.tier.*`.

| EN | DE |
|---|---|
| Urban / Rural / Mixed | Städtisch / Ländlich / Gemischt |
| Small / Medium / Large | Klein / Mittel / Groß |
| Basic / Extended / Full | Basisversorgung / Erweiterte Versorgung / Umfassende Versorgung |

---

## Import & data quality (workflow)

| EN | DE | Status |
|---|---|---|
| Upload | Hochladen | |
| Processing | Verarbeitung | |
| Pending / running / completed / failed / cancelled / partial | Ausstehend / Läuft / Abgeschlossen / Fehlgeschlagen / Abgebrochen / Teilweise abgeschlossen | status labels |
| Row count | Zeilenanzahl | |
| Rows passed | Zeilen ohne Fehler | |
| Rows rejected | Zeilen zurückgewiesen | |
| Rejection rate | Rückweisungsrate | |
| Deduplicated | Dedupliziert | import report |
| Duplication rate | Duplikatsrate | |
| Preview rows | Fall-Vorschau | |
| Run time | Laufzeit | |
| Source file | Quelldatei | |

---

## Indication review (workflow)

| EN | DE | Status |
|---|---|---|
| Review worklist | Indikations-Review | decision #11; page title shortened to the tool name in #1201 |
| Start matching | Matching starten | |
| Start reviewing | Review starten | |
| Unreviewed | Ungeprüft | |
| Match proposed by | Match vorgeschlagen von | |
| Reviewed by | Geprüft von | |
| Approved by | Freigegeben von | |
| Match rejected by | Match abgelehnt von | |
| Four-eyes principle | Vier-Augen-Prinzip | already in help text |
| Complete without normalized indication | Ohne Zuordnung … abschließen | established |

---

## Export & explore

| EN | DE | Status |
|---|---|---|
| Export allocations | Zuweisungen exportieren | see Allocation rule |
| Export period | Exportzeitraum | partly established |
| Include raw indication | Original Indikation mit exportieren | established |
| Explore data | Daten erkunden | onboarding text: „Rohdaten … im Explorer“ |

---

## Resolved decisions (binding)

| # | Question | Option A | Option B | **Decision (DE)** |
|---|---|---|---|---|
| 1 | Singular/plural Allocation in UI | Verlegung / Verlegungen | Allocation / Allocationen | Zuweisung / Zuweisungen |
| 2 | „cases“ in KPIs (`stats.overview.*`, Case Flow) | Fälle | Verlegungen | Fälle |
| 3 | Benchmarking | Benchmarking | Vergleichsanalyse | Benchmarking |
| 4 | Explore (navigation) | Explorer | Daten erkunden | Erkunden |
| 5 | Participant | Teilnehmer | Mitwirkende/Klinikpartner (?) | Teilnehmer |
| 6 | MCI cases | MANV-Fälle | MCI-Fälle | MANV-Fälle |
| 7 | Raw indication | Roh-Indikation | Unverarbeitete Indikation | Indikation (original) |
| 8 | Assignment (label) | Zuweisungstyp | Verlegungsart | Zuweisungstyp |
| 9 | Case flow / Geographic flow (module title) | Geografische Flussanalyse | Fallfluss | Geografische Flussanalyse |
| 10 | Address form Du/Sie | Sie (formal) | Du (informal) | Sie (formal) |
| 11 | Worklist | Worklist | Arbeitsliste | Arbeitsliste |
| 12 | Reject (import) | Abweisung | Fehlerhafte Zeile | Zurückgewiesene Zeile |
| 13 | Data quality traffic light labels | Niedrig/Mittel/Hoch | Schlecht/Mittel/Gut | Niedrig/Mittel/Hoch |

### Free text — additional domain terms

<!-- Add terms that come up in clinical practice or need local review. -->

```
Example:
- „Schockraum“ vs. „Traumazimmer“ → ...
- „Notaufnahme“ vs. „ZNA“ → ...
```

---

## MT prompt quick reference (copy-paste)

When bulk-translating a key prefix (e.g. `stats.benchmark.*`), use a German prompt like:

```
Übersetze Symfony-XLF-Targets EN→DE.
Regeln:
- ICU-Platzhalter {…} unverändert lassen
- IVENA, CSV, Benchmarking nicht übersetzen
- Allocation in UI-Kontext: Zuweisung / Zuweisungen
- cases in KPIs: Fälle
- Medizinische Begriffe konsistent zum Glossar glossary-i18n-de.md
- Sie-Form (formell)
Kontext-Modul: [z.B. stats.benchmark.*]
```

---

## Next steps (translation rollout)

1. **Phase 1 (tooling):** `make trans-de`, `make lint-trans-de` — see [../03-development/testing.md](../03-development/testing.md)
2. **Phase 2a — terminology audit:** existing DE entries against this glossary (Zuweisung instead of Verlegung, Leitstelle, Schockraum, …)
3. **Phase 2b — waves:** Shared/User → Content → Statistics → Import/Allocation (prefix batch MT + review per module)

---

## Tools (names)

Binding since #1201; card, page title and breadcrumb use the same name ([tools.md](../04-features/tools.md)).

| EN | DE |
|---|---|
| Indication review | Indikations-Review |
| ED match review | Abgleichsprüfung Notaufnahme |
| ED match validation | Abgleichsvalidierung Notaufnahme |
| PZC × MTS plausibility table | Plausibilitätstabelle PZC × MTS |
| Assignment conflicts | Zuordnungskonflikte |
| Encounter data preparation | Aufbereitung der Behandlungsdaten |
| Matching and review (category) | Abgleich und Prüfung |
| Data preparation (category) | Datenaufbereitung |
