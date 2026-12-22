# Onboarding overview (admin)

Admin page *Users → Onboarding* (`/admin/users/onboarding`, `ROLE_ADMIN`, #2476). It answers how many participants
finished the onboarding, where the others stand, and whether existing users acted on the
["What's new for you" card](whats-new.md). It replaces the former list of single onboarding steps
(`UserOnboardingStepCrudController`). Nothing on it changes a number shown to users.

The page has two tabs (EasyAdmin `ea:Tabs`): *Onboarding progress* and *What's new for you*; `?tab=whats-new` opens the
second one. Each account has a detail page (`/admin/users/onboarding/{id}`), linked from the list and from the action
*Onboarding* on the user's detail page in the admin.

## Participant onboarding

**Population:** every account that is not removed (`deleted_at IS NULL`, ADR 052) and holds `ROLE_PARTICIPANT` through
the role hierarchy, as the dashboard card decides (`OnboardingStepCatalog::isParticipant()`), so administrators count
too.

**Steps:** the steps of `OnboardingStepKey::orderedCases()`; a new step is counted without a change to the page. A step
counts as done by the card's rules (`OnboardingStepRules::isCompleted()`): step 1 through clinic access (owner or
access grant with `VIEW`; administrators see every hospital), step 3 through a chosen submission rhythm on every owned
hospital, a stored completion or a later stored step (#2204), every other step through its stored completion in
`user_onboarding_step`. A stored step 1 from before #1483 is ignored while the participant has no access. Step 3 does
not apply to participants who own no hospital: the funnel counts it as passed for them, so it does not dip, and their
progress *x*/*n* counts only the other five steps.

| Element | Content |
|---|---|
| KPI cards | **completed** (all steps done), **in progress** (at least one step, not all), **not started** (no step), each with the share of all participants; a card filters the table |
| Funnel | participants per step who have done it; a step counts also when an earlier step is open again (for example after the access was removed) |
| List | name (link to the detail page), registered, progress *x*/*n* with bar, current step (the first one not done), last activity (latest stored completion of a step that counts); search in name, username and e-mail, filter by status and current step, sortable by name, registration, progress and last activity, 20 rows per page with the EasyAdmin pagination (`ea:Pagination`) and table markup |

The list is computed in PHP with the card's rules, not in SQL, so it is not an EasyAdmin CRUD list: EasyAdmin could
neither sort nor filter by values that are not columns. It uses the same markup and components instead.

### Detail page

Every step with its state and the stored completion time: *done*, *done automatically* (step 1 through clinic access,
step 3 through a chosen submission rhythm), *not applicable* (step 3 without an owned hospital), *open*,
*locked: an earlier step is open* or *locked: permission missing* (all earlier steps are done, but the participant lacks
the clinic access, the allocation import or the statistics permission the step needs). A stored step 1 from before
#1483 shows its time but stays open while the participant has no access. An account without the participant role has no
steps. Below, per installed release of the "What's new for you" card: reached or not, hidden when, and per item whether
it applies, when it was first opened ("not recorded" for v0.3) and whether the account shows it done.

## What's new (per release)

A release is selectable once its row in `whats_new_release` exists; the newest is shown first (v0.4, then v0.3).

| Element | Content |
|---|---|
| **Reached** | accounts that are not removed, were created before the release was installed and have at least one item that applies (`WhatsNewService::isReached()`, `appliesTo()`), whether or not they hid the card |
| **At least one item opened** | reached accounts with a record in `user_whats_new_item_click` for the release; "not recorded" for releases shown before clicks were recorded (v0.3) |
| **Card hidden** | reached accounts with a row in `user_whats_new_dismissal` for the release |
| Items | per item: reached accounts it applies to, accounts who opened it (bar), and accounts whose state shows it done (`WhatsNewService::isDone()`: display name set, two-factor sign-in active, every owned hospital has a submission rhythm), "–" where the account cannot tell |

"Applies" is the item's audience, also once the user has done what it asks: the two-factor item applies wherever
two-factor sign-in is available, although the card hides it once it is set up.

## Cost

The page applies the rules per account (one access lookup per participant and item), so it reads every account that is
not removed on each request. That is fine for the number of accounts of a participating-hospital installation; a much
larger installation would need a projection.

## Code locations

| Area | Path |
|---|---|
| Page | `src/Admin/UI/Http/Controller/Onboarding/OnboardingOverviewController.php`, `src/Admin/UI/Twig/templates/user/onboarding/index.html.twig` |
| Participant onboarding | `src/Onboarding/Application/Overview/` |
| What's new adoption | `src/Onboarding/Application/WhatsNew/WhatsNewOverviewService.php` |
| Reads | `src/Onboarding/Infrastructure/Query/OnboardingOverviewQuery.php` |
