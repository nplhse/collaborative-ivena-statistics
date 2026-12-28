# UI review checklist (Top 30)

**Audience:** Authors and reviewers of changes to the user interface, people and agents.

The checklist asks whether a page follows the [design guidelines](design-guidelines.md). The guidelines hold the rules and
the reasons. This page does not repeat them.

## How to use it

The scope of the check follows the change. The rules of the guidelines apply in every case:

| Change | Check |
|---|---|
| Text or a small correction | the changed place, in the languages concerned |
| Local visual change | the page, in the variants the change can affect (width, dark mode, language), and the areas you touched |
| New or substantially changed page | [short check](#short-check), all 30 areas, the [flows](#flows) and [privacy](#privacy) |
| New shared component | its variants and states, UI-10, UI-23 and UI-25 |
| Changed shared component | representative uses, including special cases and plugins |
| Release candidate | all areas on the [reference pages](design-guidelines.md#page-structure) |

Use the questions while you plan, too. Look at the rendered page, not only at the template. Compare it with a page of the
same type.

Answer with *yes*, *no* or *not applicable*. Rate each *no*:

- **Error:** a MUST rule is broken, or the page is misleading or not usable for some people. In the changed parts, it MUST be fixed before the merge.
- **Inconsistency:** a SHOULD rule is not followed. Fix it, or give the reason in the pull request.
- **Polish:** small improvement. Fix or note it.

**The identifiers UI-01 to UI-30 are permanent.** Use them in issues, pull requests and findings. Questions may change, the
identifiers do not ([rule](design-guidelines.md#using-the-review-areas-as-references)).

## Short check

1. Which reference page or component does the change follow?
2. Which question does the page answer, and does its order follow that question? One `h1`?
3. Does every colour have a meaning from the guidelines?
4. Are numbers and data states shown by the rules, in German and English?
5. Are the empty, loading, error and withheld states done?
6. Does it work at 375 px, in dark mode and with the keyboard?
7. Do scope, period and filters survive?
8. No own CSS where Tabler has a class?

## Visual foundations

| ID | Area | Questions |
|---|---|---|
| UI-01 | Spacing system | Are all distances steps of the scale? Are custom values justified by geometry or data? Does the page follow the [vertical rhythm](design-guidelines.md#vertical-rhythm)? |
| UI-02 | Proximity and grouping | Is the distance between groups larger than inside them? Does each label stand next to its value? |
| UI-03 | Alignment and grid | Do cards, headers and tables share their left and right edges? Is the page container the default one? Are icons, badges and figures of different size aligned with their text, without a manual correction? |
| UI-04 | Visual hierarchy | Is the content that answers the question of the page the most visible one? Is each prominent figure needed for it? Does nothing secondary use a strong colour? |
| UI-05 | Typography | Does every heading have the class of its role, and a level that follows the structure? Do long names and German texts wrap without a loss? |
| UI-06 | Colour and semantics | Which of the four kinds of colour is it? Does a category with an entry in [domain-colours.md](domain-colours.md) use its colour, and a category without one stay neutral? Is a domain colour not read as a rating? If several domains have colours, is each one named and separated? |
| UI-07 | Borders, radius, elevation | Are borders and radius the Tabler defaults? Do only floating elements have a shadow? Is a card inside a card avoided, or justified? |
| UI-08 | Visual density | Does the density match the task? Is no area nearly empty and no table cramped? |

## Components and layout

| ID | Area | Questions |
|---|---|---|
| UI-09 | Page structure | Is the order of the page parts the standard one? |
| UI-10 | Component consistency | Is there a shared component for this? Do elements with the same function look the same on other pages? |
| UI-11 | Action hierarchy | Is each button in the right role? Is there one primary action per decision? Is red used for loss only? Is the order Cancel, then primary? |
| UI-12 | Iconography | Is the icon already used with this meaning? Is the size a Tabler size? |
| UI-13 | Forms and filters | Does every field have a label? Do errors say what to do? Do inputs stay after an error? Is a double submit harmless? Are active filters visible? |
| UI-14 | Navigation | Do breadcrumb, menu entry and title use the same words? Is the active entry marked? |
| UI-15 | Progressive disclosure | Are rare options out of the way? Is nothing hidden that is needed to read a figure? |

## Data visualisation

| ID | Area | Questions |
|---|---|---|
| UI-16 | Tables and lists | Are numbers right-aligned with a unit? Are sorting and paging the shared ones? Does the title of a row open the record, without a second link that only opens it? Do the actions of a row use `rowActions`, with at most one primary action and only actions the user may run? Do headers have a scope? |
| UI-17 | Charts and legends | Are title, axis, unit, legend and tooltip complete? Are ticks round, and whole numbers for counts? Do domain categories have their colours? Do compared charts share scale, order and unit, or say that they differ? Is there an alternative without sight and mouse? |
| UI-18 | Key figures | Does the figure have a unit and a period? Is its population clear, from the central figure or next to it, if it may be shown? Is a small share not rounded to 0 %? Is it a `KpiCard`? |
| UI-19 | Statistical integrity | Do bars start at zero? Are zero, missing, not applicable and withheld different, and is incomplete data marked at the central figure, also at a zero, for the users who may see this? Is a period without data a gap, and a period with partial data marked? Does a moving average have a fixed calendar window? Is a seasonal view named as one? Is the palette neutral when nothing is rated? Do the shown totals and `n` follow the privacy rules, without a new avoidable leak (ADR 058)? |

## Interaction and accessibility

| ID | Area | Questions |
|---|---|---|
| UI-20 | System states | Are loading, empty, error, disabled, success and withheld done with the shared patterns? Does content load without a layout shift? Is a progress bar based on a measured progress? |
| UI-21 | Interaction feedback | Are hover, focus, active and selected visible? Does every action confirm its result? Is there a reaction at once when an action takes longer? |
| UI-22 | Responsive design | Does it work at 320, 375, 768 and 1440 px and at 200 % zoom? Is nothing cut off? Were long hospital names and German texts used? |
| UI-23 | Accessibility | Does every control have a name and a visible focus? Is the contrast sufficient in both modes? Are ids unique? Do heading levels follow the structure? |

## Governance

| ID | Area | Questions |
|---|---|---|
| UI-24 | Design system compliance | Which SHOULD rule was not followed, and why? Is no MUST rule broken? Are colours, tokens and components the existing ones? |
| UI-25 | Extensibility and maintainability | Is a repeated pattern in one place? Does a component change need a new plugin API version? Which pages use the component? |

## Interaction quality

| ID | Area | Questions |
|---|---|---|
| UI-26 | Predictability | Does the control do what its label says? Does nothing change without an action? Is an action with loss confirmed, and is there a way to correct a mistake? |
| UI-27 | Modality and focus | Is a modal needed, or is a page or drawer better? Does Escape close it, and does the focus return? |
| UI-28 | Motion | Does the motion explain a change? Does it stop with reduced motion? Does an update keep position and size of the content? |
| UI-29 | Cognitive load | Can a new user name the purpose of the page in a few seconds? Is no input asked twice? Is content that does not serve this purpose left out or moved further down? |
| UI-30 | Context and continuity | Do scope, period, filters, sorting and position survive the next step and the way back? |

## Flows

Check a flow when a change touches one of its steps:

| Flow | Steps | Questions |
|---|---|---|
| Analysis | choose scope and period, set a filter, change the analysis, change the language | Is the context the same after each step? Is it visible in the header? |
| Detail and back | filter a list, open a record, go back by breadcrumb and by browser | Are filters, sorting and page kept? |
| Comparison | start, edit, end | Are both sides named the same way everywhere? Does ending keep the first side? |
| Import | choose a file, submit with an error, correct it, follow the progress, open the result | Are inputs kept after an error? Is the next step clear? |
| Administration | find a record, change it, confirm, see the result | Is a confirmation asked only for loss? Does the user return to the list? |

## Privacy

For every page with hospital or patient related figures: Do charts, tooltips, counts, sort orders, error texts and the page
source show nothing that the withheld state hides?
