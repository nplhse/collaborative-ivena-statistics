# ADR 050: Chosen submission rhythm per hospital instead of the derived upload cycle

**Status:** accepted

## Context

Hospitals submit their IVENA exports at different paces: most monthly, some quarterly, a few once a year (#2101).
Two parts of the application assume a pace today:

- **Reminder** (Engagement): `engagement.monthly_reminder` goes out on the first working day of every month and asks
  for the previous month (`MonthlyReminderDispatchGuard`, `MonthlyReminderPeriodResolver`). A quarterly hospital gets
  two reminders a quarter for months it does not intend to send separately.
- **Upload cycle** (Import, #770): `ImportCyclePolicy` derives each hospital's usual cycle from the median gap between
  its uploads of the last 12 months and marks the next upload as delayed after 1.5 and late after 3 cycles
  (`import_cycle_check`, admin badge). The cycle is guessed: a hospital needs four uploads in twelve months before it is
  judged at all, a yearly hospital never gets there, and after one long pause the guess drifts.

The data quality hint "Data up to date" (`DataFreshnessCalculator`, #578) assumes monthly uploads as well: in a period
that reaches today it lists every hospital whose data ends before the month before last.

Options considered:

1. **Keep deriving the cycle**, only tune the factors. No setting, but a yearly hospital still cannot be judged, and the
   reminder cannot follow a pace that is only guessed after the fact.
2. **Chosen rhythm for every hospital, default `monthly`.** Simple, but hospitals that already upload quarterly would be
   reported as late by the migration itself, until somebody sets their rhythm.
3. **Chosen rhythm, default "not chosen".** Hospitals that chose a rhythm follow it; all others keep today's behaviour.

## Decision

Option 3 (maintainer decisions R1–R6 on #2101).

1. **Setting.** `Hospital` gets a nullable `submission_rhythm`: `monthly`, `quarterly` or `yearly`. The migration sets
   nothing, so every existing hospital starts as *not chosen*. Whoever may edit the hospital (`HospitalVoter::EDIT`: its
   owner on the edit page under *My hospitals*, administrators in the admin hospital view) may set or clear it. Changes
   are audited like the other hospital fields (`Hospital` is `#[Audit\Audited]`).
   The owner sets it on the page *Participation* of the hospital's edit pages, together with the participation
   switch and the date since when the hospital takes part: both describe the commitment to the project, not master
   data. While no rhythm is chosen, the page suggests one from the observed upload cycle (`ImportCyclePolicy`):
   up to 45 days monthly, up to 182 days quarterly, above that yearly (the monthly *delayed* and the quarterly *late*
   deadline of decision 3). The suggestion is a hint only; nothing is preselected or stored without the owner's
   choice, and a hospital with too few uploads for a usual cycle gets none.
2. **Not chosen means today.** Without a chosen rhythm the reminder stays monthly, the upload cycle is still derived by
   `ImportCyclePolicy`, and data freshness keeps the monthly rule. Nothing changes for a hospital until its rhythm is set.
3. **Fixed deadlines per rhythm** replace the derived cycle in the assessment. The values are days since the last
   successful allocation import, as today, and live in the app configuration (`app.import.cycle.rhythms`):

   | Rhythm | Expected cycle | Delayed after | Late (overdue) after |
   |---|---|---|---|
   | monthly | 30 | 45 | 90 |
   | quarterly | 91 | 120 | 182 |
   | yearly | 365 | 425 | 545 |

   Today's factors are not reused: three cycles would make a yearly hospital overdue only after three years. A hospital
   with a chosen rhythm is judged from its first successful allocation import on; `minimum_imports` and the history
   window only apply to the derived cycle, and the last import is looked up without the window, because a yearly
   hospital is late only after 545 days. A hospital with a chosen rhythm and no successful allocation import at all has
   no assessment, like a hospital with too little history today.
4. **The derived cycle stays as a hint.** For a hospital with a chosen rhythm, the admin badge tooltip names both the
   chosen rhythm and the observed cycle when one can be derived ("chosen: quarterly, observed: ~30 days"). It does not
   change the status. `import_cycle_check` logs and counts what the assessment says, chosen or derived.
5. **Reminder per period.** The reminder goes out on the first working day after the end of the hospital's period and
   asks for that period (the *upload period*):

   | Rhythm | Sent on the first working day of | Asks for (upload period) | Dispatch period key |
   |---|---|---|---|
   | not chosen, monthly | every month | the previous month | `2026-11` (unchanged) |
   | quarterly | January, April, July, October | the previous quarter | `2026-Q3` |
   | yearly | January | the previous year | `2026` |

   The content keeps its sections with the period unit swapped. Key figures and comparison describe the *reporting
   period*, the period before the upload period, as the monthly reminder does today (the upload period is usually not
   in the database yet):

   | Section | Monthly (today) | Quarterly | Yearly |
   |---|---|---|---|
   | Key figures | reporting month | reporting quarter | reporting year |
   | Comparison | previous month | previous quarter | previous year |
   | Trend | 12 months up to the upload month | 8 quarters up to the upload quarter | 12 months of the reporting year |
   | Submission history | 12 month tiles up to the upload month | 4 quarter tiles up to the upload quarter | 3 year tiles up to the upload year |

   The yearly trend shows the months of the reporting year, not the upload year: a yearly hospital has usually not sent
   any month of the upload year when the reminder goes out, so that chart would be empty. The type key
   `engagement.monthly_reminder`, the dispatch table and the stored preferences stay; only the texts become neutral
   ("Data submission reminder" / "Erinnerung an die Datenlieferung"). A daily scheduler run checks every participating
   hospital and sends only to those whose period ended before the current one; one dispatch per hospital, period and
   trigger keeps the deduplication of ADR 016.
6. **Data freshness.** In a period that reaches today, a hospital with a chosen rhythm is listed only when its data ends
   before the end of the period before last (on 6 December 2026: monthly 31 October 2026, quarterly 30 June 2026,
   yearly 31 December 2024). Hospitals without a chosen rhythm keep the monthly rule. Finished periods are unchanged:
   they are still checked against their own last day, for every rhythm.
7. **Admins see what is missing.** The admin hospital list gets a column with the rhythm, where *not chosen* is a grey
   badge for participating hospitals, and the detail page names it next to the upload cycle with a hint that the
   derived cycle applies until a rhythm is chosen. The list can be filtered by rhythm (monthly, quarterly, yearly, not
   chosen) and by upload cycle status (on track, delayed, late, no regular cycle). Asking owners to choose the rhythm
   in the participant onboarding is a separate step (#2204).

## Consequences

**Positive:**

- Reminder, deadlines and the freshness hint follow what the hospital actually agreed to, and yearly hospitals can be
  judged at all.
- The migration changes no status, no reminder and no number: every hospital starts as *not chosen*.
- The admin sees in the tooltip when a chosen rhythm and the observed uploads disagree.

**Negative:**

- Two ways of judging a hospital live side by side as long as some hospitals have no chosen rhythm; the docs and the
  badge have to say which one applies. The admin filters and the onboarding step (#2204) are meant to shorten that
  phase.
- The reminder needs period logic for three units (month, quarter, year) instead of one, and the type key keeps the
  word "monthly" although the reminder is no longer always monthly.
- A wrong rhythm hides a late hospital (yearly instead of monthly) until somebody corrects it; the observed cycle in the
  tooltip is the only hint.

## Statistics impact

Case counts, shares, filters, period boundaries and comparison groups of the statistics do not change. The data quality
hint "Data up to date" changes (decision 6): hospitals with a quarterly or yearly rhythm are no longer listed as out of
date within their period; the hint does not enter the score. *My hospitals* coverage and gaps are unaffected (they are
based on import periods, not on upload frequency). The admin dashboard card "Active hospitals" and the platform figure
in the reminder are changed separately by #2111 on top of the assessment above.
