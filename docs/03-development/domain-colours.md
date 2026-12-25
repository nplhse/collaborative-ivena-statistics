# Domain colours

**Audience:** Everyone who shows a clinical or organisational category in colour, in the core or in a plugin.

This page is the only reference for colours with a fixed meaning in the domain. Look here before you give a category a
colour. The [design guidelines](design-guidelines.md#colour) define the other kinds of colours. The key words MUST, SHOULD
and MAY are used as described [there](design-guidelines.md#key-words).

## Three layers

| Layer | Question | Owner | Example |
|---|---|---|---|
| Identity | Which colour belongs to the category? | this page | urgency 1 is red |
| Token | Which value has it here? | [`domain-colours.css`](../../assets/styles/domain-colours.css) | `--app-urgency-1`, the Tabler red |
| Presentation | How does a component use it? | the component | light badge with text, full bar in a chart |

## Rules

- An established colour of a category MUST be defined on this page and in one stylesheet, and nowhere else. There are two exceptions: e-mails keep literal values in one PHP class, and a plugin defines the colours of its own categories in its own stylesheet and docs.
- If a category from this page is shown in colour, it MUST use its colour from this page. This holds for charts, legends, badges, tables, key figures, tooltips and plugins.
- A component MUST NOT assign a colour to a category. It receives the category and uses its token.
- The value MAY differ between light and dark mode and between text, background and border. The colour MUST stay recognisable.
- A category SHOULD be neutral if it has no entry here. It is not necessary to use colour for a category that has one.
- A domain colour MUST NOT be read as a status. Urgency 3 is green, but it is not "good". Do not use a check mark or a warning sign with it.
- Colour MUST NOT be the only way to recognise a category. Show the name or the code.
- A new entry SHOULD respect the existing ones, needs a reason, and is approved by the maintainer.

Two domains MAY use the same colour for different categories. Within one domain, each colour MUST have one meaning.

One view MAY show several domains with colours, for example urgency and MTS. Then the reader has to see at once which colour
belongs to which domain:

- Each domain MUST have its own heading, legend title or column header.
- The domains SHOULD be separated visibly, for example in two charts, two columns or two groups of a legend.
- One legend MUST NOT mix the categories of two domains without naming the domains.

## Established colours

| Domain | Category | Colour | Reason | Use | Exceptions |
|---|---|---|---|---|---|
| Urgency | SK1 (Notfallversorgung) | red | convention of IVENA, known to all users | charts, badges, bars | e-mails, see below |
| Urgency | SK2 (Stationäre Versorgung) | yellow | same | same | same |
| Urgency | SK3 (Ambulante Versorgung) | green | same | same | same |
| MTS (ED visit plugin) | Sofort | red | Manchester Triage System | plugin pages, allocation list | |
| MTS | Sehr dringend | orange | same | same | |
| MTS | Dringend | yellow | same | same | |
| MTS | Normal | green | same | same | |
| MTS | Nicht dringend | blue | same | same | |
| Gender | Männlich | blue, the primary blue of the application | established, so that users recognise the group at once | charts, bars, legends | e-mails, see below |
| Gender | Weiblich | rose | same | same | same |
| Gender | Divers | light violet | same | same | same |

The care level of a closure (SK1 to SK3) is the same category as the urgency of an allocation and has the same colours.

The colours of gender carry no meaning beyond telling the groups apart. "Unbekannt" is not a category with a colour. It is
light grey, in charts with the token `--app-gender-unknown`, which is not part of the plugin API. The maintainer chose the established colours on 2026-12-25 (#3002). Tones without a stereotype (cyan, indigo,
bronze) were tried first. They did not fit the application, and users would have had to learn them. Rose and violet are
softer than the Tabler pink and purple, so that rose is not close to the red of urgency 1.

Männlich has the same blue as side A in a comparison. This is accepted, because the name of the category is always shown.

**Data coverage** is a status, not a category: blue for data and yellow for a possible gap, defined in
`assets/styles/app.css` (`.coverage-cell`). Every state also has a mark besides its colour, see
[Data coverage of a period](design-guidelines.md#data-coverage-of-a-period).

**Not domain colours:** hospital size, care level and location, assignment types, closure reasons. They are neutral, or use
the chart palette. Hospital size, care level and location are neutral text in tables and on pages: size and care level with
a level indicator, location with an icon. In the Case Flow bars and on the map they use one
blue hue from light to dark.

## Contrast of the values

Measured on 2026-12-22 in Chrome with Tabler 1.8.3. The card is white in light mode and `#262626` in dark mode. Tabler has the
same base value in both modes. Only the soft badges and the background change. WCAG 2.2 AA asks for 3:1 for graphics and 4.5:1
for small text.

| Colour | Value | On the card, light | On the card, dark | Text on the soft badge, light / dark | Text on the solid badge |
|---|---|---|---|---|---|
| Red | `#d33637` | 4.82 | 3.14 | 7.25 / 5.43 | 4.62 |
| Orange | `#c14e00` | 4.82 | 3.14 | 7.09 / 5.53 | 4.62 |
| Yellow | `#f59f00` | **2.13** | 7.09 | 7.28 / 6.41 | 8.40 |
| Green | `#008424` | 4.85 | 3.12 | 6.29 / 6.08 | 4.65 |
| Cyan | `#017d90` | 4.84 | 3.13 | 6.49 / 5.86 | 4.64 |
| Indigo | `#4263eb` | 4.98 | 3.04 | 7.02 / 5.51 | 4.77 |

Gender has no badges, so only the contrast on the card counts (calculated on 2026-12-25):

| Category | Value | On the card, light | On the card, dark |
|---|---|---|---|
| Männlich | `#066fd1` | 5.00 | 3.03 |
| Weiblich | `#d4587f` | 3.82 | 3.96 |
| Divers | `#9e80d1` | 3.25 | 4.66 |
| Unbekannt (charts) | `#8f959d` | 3.02 | 5.01 |

Consequences:

- Badges reach the contrast in both modes, with the Tabler text colours.
- Yellow in light mode does not reach 3:1. A yellow bar, line or segment MUST have its name or value as text, or an outline that reaches 3:1.
- Text MUST NOT use the plain colour. In dark mode, no colour except yellow reaches 4.5:1.
- Red and green have the same brightness (1.0:1 to each other). The same holds for cyan and indigo. Without colour vision or in a black and white print they look alike. Order, direct labels or patterns MUST tell them apart, and neighbouring segments SHOULD have a separating line.
- The three colours of gender differ in brightness, but only by about 1.3:1 from one to the next. In a black and white print the labels and the separating lines tell them apart.

## Technical solution

[`assets/styles/domain-colours.css`](../../assets/styles/domain-colours.css) defines the tokens, based on the Tabler colours,
so that light and dark mode work without extra rules:

```css
:root {
    --app-urgency-1: var(--tblr-red, #d33637);
    --app-urgency-2: var(--tblr-yellow, #f59f00);
    --app-urgency-3: var(--tblr-green, #008424);
    --app-urgency-2-outline: color-mix(in oklab, var(--app-urgency-2) 86%, black);
    --app-gender-male: var(--tblr-blue, #066fd1);
    --app-gender-female: #d4587f;
    --app-gender-other: #9e80d1;
    --app-gender-unknown: #8f959d;
}
```

The prefix `--app-` exists already (`charts.css`). The key is the value of `AllocationUrgency`, or the
`colorKey()` of `AllocationGender`. A token
that ends in `-outline` exists only for a colour below 3:1: 3.18:1 on white for yellow. In dark mode the yellow itself has the contrast.

| Place | Use |
|---|---|
| CSS, Twig | classes from the same stylesheet: `.bg-urgency-1` for a bar or a legend dot, `.badge-urgency-1` for a solid badge, `.badge-urgency-1-lt` for a light badge. Gender has only `.bg-gender-male`, `-female` and `-other` |
| PHP | builds the class from the enum value. `BadgePalette` names the badge classes next to the labels, also for the care level of a closure |
| JavaScript | the chart data contains the key of the category (`colorKey` per series, `colorKeys` per row, for example `urgency-1` or `gender-male`). `categoryColor()` in `chart-colors.js` reads the token from the page. A key without a token is neutral |
| Charts | full opacity, so that tone and contrast are those of the bars and badges. Yellow bars have the outline, yellow lines a marker with the outline on every point. A heatmap colours the amount, not the category |
| Export as PNG | uses the values for light mode, because the image has a white background |
| Theme change | without effect as long as both modes have the same value. If a token gets an own value for dark mode, charts read it again and update |

**Why not a definition in PHP or JSON:** both would have to generate CSS, and the browser needs CSS anyway. The stylesheet can
be read by all others.

**Reading the value in JavaScript:** the browser returns `oklch(…)`, not a hex value. ApexCharts 8.10 draws and exports such a
colour, but does not apply its opacity to it. In a test, bars with `oklch()` were stronger than bars with the same colour as
`rgb()`. The script therefore converts the value to `rgb()` first. A token with `light-dark(…)` would be returned as this text,
so the script has to read the computed `color` of an element.

**Administration pages** do not load Tabler. The fallback in the token repeats the Tabler value, so the colours are the same
as on all other pages. Check the three values when Tabler is updated. Measured on 2026-12-24 with the start page of the
administration, on the page background (`#ffffff` light, `#171717` dark):

| Colour | Light | Dark |
|---|---|---|
| Red | 4.82 | 3.72 |
| Yellow | 2.13, outline 3.18 | 8.40 |
| Green | 4.85 | 3.69 |

**Exception:** e-mails do not support custom properties. They keep literal values in one PHP class, which names this page.

**Tests:** each value of `AllocationUrgency` has a token and its classes in the stylesheet (`UrgencyColourStylesheetTest`), and so has each value of
`AllocationGender` (`GenderColourStylesheetTest`).
`chart-colors.test.js` and `analysis-chart-category-colors.test.js` check the colours and outlines of the charts.

## Plugins

- A plugin MUST use the colours of the core for the categories of the core.
- A plugin MAY define colours for its own categories. The name starts with the name of the plugin, for example `--ed-visit-mts-red`. It MUST NOT redefine a name that starts with `--app-`.
- The colours of a plugin MUST work in light and dark mode and follow the rules above. The plugin documents them in its own docs. MTS moves there when the plugin leaves this repository.
- **Public part of the plugin API:** only names that exist and are tested. The names for urgency (#2995) and gender (#3002) are public, because plugins have to use both. A planned name MUST NOT be listed in `plugin-api.md`. The values, other tokens and the JavaScript function are internal until a plugin needs them.
