# Directional indicators

**Audience:** Developers changing comparison markup in statistics views.

Colour shows how a change is **assessed**, not its sign (#1230). Green means favourable, red unfavourable. A change that is neither stays grey; the sign (`+`/`-`) and, on `KpiCard`, the trend icon still show the direction. A higher share is not automatically better, so each place decides per metric whether more is better, worse, or neutral. The assessments listed below are product decisions for this application.

## Delta

`Statistics:DeltaIndicator` ([`DeltaIndicator.php`](../../../src/Statistics/UI/Twig/Components/DeltaIndicator.php)) formats one numeric change.

| Prop | Values |
|------|--------|
| `value` | Number or `null`. `null` renders nothing; the caller shows an em dash when the column must stay filled. |
| `unit` | `count` (`+12`), `decimal` (`+1,2`), `percent` for a relative change (`+1,2%`), `pp` for the difference between two shares (`+1,2 pp` / `+1,2 %-Punkte`), `minutes` (`+1,2 min`). See [Percentage points](#percentage-points). |
| `display` | `badge` (default) or `text`. |
| `whenZero` | `hide` (default) or `neutral`. Neutral is grey, without a leading `+`. |
| `colorizeTrend` | `false` (default): every change is grey. `true`: an increase is green, a decrease red. Same meaning and default as on `KpiCard`. |
| `invertTrend` | `true` swaps green and red for figures where more is worse. It only applies together with `colorizeTrend`; without it the change stays grey. |
| `unitInPrint` | `false` leaves the unit "pp" out in print, for narrow columns. The page then names the unit once, as the transport time profile does (#3189). |
| `ariaKey` | Statistics translation. The `{delta}` placeholder is the formatted value. |
| `title`, `extraClass` | Optional tooltip and extra CSS class. `data-testid` is a normal HTML attribute. |

Positive values start with `+`. Neutral values are `bg-secondary-lt` or `text-secondary`; with `colorizeTrend` a favourable change is `bg-green-lt` / `text-green` and an unfavourable one `bg-red-lt` / `text-red`. Zero is always grey.

Every call site sets `colorizeTrend` explicitly. All current uses show descriptive differences against a comparison, where more is neither better nor worse, so they set `:colorizeTrend="false"`:

| Where | Delta | Why neutral |
|------|------|------|
| Top Lists comparison (`RankingTable`, count and share on side B) | count, pp | Rank and volume, not quality |
| Case Flow segment tables | pp | Segment share against its parent population |
| Hospital-population representativity | pp | Any deviation from the population is equally relevant |
| Closed-department share bars | pp | Share during closures against regular operation |
| Monthly-report distribution legend | pp | Case mix (urgency, gender) |
| Benchmarking indication-mix delta column | pp | Case mix |
| Closure volume windows (absolute and relative) | decimal, % | Observed against expected volume |
| Transport Time Profile percent badges | pp | Depends on the time class; the heat cell shows direction and size |

The Transport Time Profile shows a badge only when the heat threshold says so.

Do not use this component for:

- The executive scorecard (`above` / `below` / `ok`)
- Monthly-report KPI tiles (`KpiCard` with `colorizeTrend` / `invertTrend`)
- Compare tiles and the indication-mix ratio column
- DataTable badges

## Heat cells of the Transport Time Profile

A cell is blue when its share is higher than the overall share and orange when it is lower. A stronger colour means a larger deviation, and a small deviation has no colour. The colours carry no rating (#3298). The legend above the table names both directions.

## Heatmap and indication mix of a comparison

The weekday heatmap of Benchmarking and Insights compare shows the difference of the shares in percentage points: orange is lower on side A, blue is higher, grey is about equal (less than 0.2 points). The strong colours start at half of the largest difference, but not below 0.5 points, so that small differences look small (#3460). The legend names both directions. The ratio badges of the indication mix are grey. A higher share is not better or worse.

## Compare tiles

[`_kpi_compare_tiles.html.twig`](../../../src/Statistics/UI/Twig/templates/_kpi_compare_tiles.html.twig) (overview self-benchmark, forced allocations on the overview, benchmarking, insights compare) colours the difference and the ratio badge by the same assessment:

| Metric | Assessment |
|------|------|
| Share with physician (`with_physician`), resuscitation room (`resus`), cath lab (`cathlab`) | more is favourable |
| Cases per day (`cases_per_day`) on the overview | more is favourable: the scope is compared with its own earlier period (`rateVolume`) |
| Allocations, cases per day in benchmarking and insights compare | neutral (grey): a hospital always has fewer cases than a larger scope |
| Mean transport time (#3298), median age, 80+, night, weekend, forced allocations and their share (#3199) | neutral (grey) |

The assessment of the shares is defined once, in `BenchmarkMetricKey::isRated()`. The monthly report also shows the mean transport time in grey.

The tone follows the difference as shown, rounded to its display precision: `+0,04` pp is shown as `+0,0` and stays grey. A ratio above 1 always comes with a positive difference, so the badge shares the tone. When the comparison value is 0 the ratio is undefined (`BenchmarkMetric::hasRatio()` is false); the badge then shows a grey `n/a` with “Ratio not computable” as title and hidden text instead of `0,0×` (#1231).

**Comparison value 0 (#1252).** Ratio and relative difference are then undefined: `BenchmarkMetric::$ratio`,
`$relativeDelta` and `BenchmarkDistributionBucket::$ratio` are `null` (the relative change on Overview and monthly
report was already `null`). Every consumer treats `null` as "no ratio", never as 0:

- The Overview benchmark scorecard compares the own value with 0: above 0 is "above", 0 is "within".
- The baseline hints of the monthly report and reminder skip 0 % against 0 % and a baseline period without any
  case (it has no rate, not a rate of 0 %, see #1788); a positive value against a real 0 % is a rise in percentage
  points.
- The indication mix only lists buckets with a ratio (its minimum counts already keep the comparison share above 0).
- The benchmark insights only use median age and mean transport time when the ratio exists.

**No value on a side (#1788).** A side without cases has no share, and a side without a case with an age or a valid
transport time has no median age or mean transport time: `BenchmarkMetric::$primaryValue` or `$comparisonValue` is
`null`, and so are `$absoluteDelta`, `$relativeDelta` and `$ratio`. The tiles then show "No comparison possible" with the
reason (#3091): "no cases" for a side without cases, "not available" for a side whose cases have no age or valid
transport time (`$primaryMissing`, `$comparisonMissing`, #2996), the hidden text for a hidden side, or "Too few cases" when
the report leaves out the ratios (`suppressRatios`). Below, only a side with a value that may be shown appears. Case
counts stay values (0 cases). The same holds for the distribution bars and the weekday
heatmaps of Benchmarking and Insights compare: `BenchmarkDistributionBucket::$primaryShare` / `$comparisonShare` and
the heatmap share matrices are `null` for a side without cases, the bar stays empty and shows `n/a`. In the heatmap tooltip the
difference is `n/a` as well, or "hidden" when a side is hidden by the small-cell rule. The monthly report
and reminder show `—` for their shares without allocations. In the Transport Time Profile, a time bucket without cases
has no share in the gender, urgency, physician, resource and transport rows: the cell shows `—`, with no difference
badge and no heat colour (#2006). The bucket still counts 0 cases, and the overall rate of a row is unchanged. The
gender and urgency charts of the profile draw no column for such a bucket and name "No cases" in the tooltip (#2156).

## Insight arrows

The arrow of an insight shows the direction. Its colour is the assessment (`HospitalInsight::$favourable`, #3298):

| Insight | Colour |
|------|------|
| Share with physician, resuscitation room (overview and monthly reminder) | as on the compare tiles |
| Fewer rejected records (monthly reminder) | green |
| Number of allocations against an earlier period | more is green, fewer is red: for a hospital, more cases are favourable |
| Indications, resuscitation (CPR) | grey |
| Transport Time Profile | always grey: it compares time groups, not periods |

## Percentage points

The difference between two shares (20,0 % → 25,0 %) is a change in percentage points (+5,0), not a relative
change (+25 %). Never label it with `%`.

| Where | How |
|------|-----|
| `Statistics:DeltaIndicator` | `unit="pp"`. The title defaults to the spelled-out unit unless `title` is set; screen readers get `stats.unit.percentage_points.spoken`, which is shorter. |
| Other statistics markup | `{{ include('@Statistics/_percentage_points_unit.html.twig') }}` after the number: short unit visible, spelled-out unit as `title` and visually hidden text. |
| Engagement texts and e-mails | `'monthly_reminder.unit.percentage_points'\|trans({}, 'engagement')`, appended after a space. |

Translation keys: `stats.unit.percentage_points.short` (`pp` / `%-Punkte`), `stats.unit.percentage_points.long` and
`stats.unit.percentage_points.spoken` (`statistics`), `monthly_reminder.unit.percentage_points` (`engagement`). Relative changes such as month-over-month
allocation counts or closure volume deviations stay `percent`.

## Rank shift

[`_rank_shift_badge.html.twig`](../../../src/Statistics/UI/Twig/templates/_rank_shift_badge.html.twig) stays a separate include: new, up, or down. Top Lists comparison and the Transport Time Profile ranking use it. Do not fold rank movement into `DeltaIndicator`. Up and down are grey, because a higher rank only means more cases (#3298). “New” is blue.

The rank shift badge and `DeltaIndicator` hide their short label from screen readers and carry the full sentence as visually hidden text (#3368).
