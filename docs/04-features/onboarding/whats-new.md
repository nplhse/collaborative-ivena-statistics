# What's new for you (dashboard)

A dashboard card that tells users with an existing account what an update brings for them (#1485). It is not a
modal and not a tour: it sits in the right column below the onboarding card, lists at most a few items with one action
each, and can be hidden. People who register after the update never see it; they get the regular
[participant onboarding](participant-onboarding.md) and meet the features as they are. The texts ship with the
application, so the card works on every installation, with or without a blog.

## Who sees it

Only the newest installed release can be shown (#2488). Its card is shown when all of these hold:

| Condition | Source |
|---|---|
| The release is the newest one installed on this installation | a row in `whats_new_release`, inserted by the release's migration with the time it runs; of the releases in `WhatsNewService::RELEASES` with a row, the first (newest) |
| The account is older than that row | `user.created_at < whats_new_release.installed_at` |
| The user has not hidden it | no row in `user_whats_new_dismissal` for the user and release |
| At least one item applies to the user | see below |

A fresh installation runs the migration at install time, so all of its users are created later and none sees the card.
Once a newer release is installed, older releases are never shown again, also when the user hides the newer one; if
the newest release does not apply to the user, there is no card. There is no time limit: the card stays until the user
hides it or a newer release is installed, so participants who sign in once a quarter or a year still see it.

## Items of v0.5

Installed by migration `Version20261228120000`.

| Item | Shown to | Action |
|---|---|---|
| Open allocations directly: a row of the list opens the allocation (#3228) | participants (`ROLE_PARTICIPANT`, which the list needs) | the allocation list |
| Forced allocations and closures in the overview (#3199) | users with the statistics permission of a hospital (owner or grant) | the statistics overview |
| Trends by calendar month in the Analysis Explorer (#2997) | every user | the Analysis Explorer |
| Choose how often your hospital submits data (#2101) | as in v0.4: owners with a hospital without a submission rhythm | as in v0.4 |

The curve of closures and the data coverage are not items; they are announced in the release notes.

## Items of v0.4

Installed by migration `Version20261212165012` (#2477). Clicks on its items are recorded from the start.

| Item | Shown to | Action | Done according to the account |
|---|---|---|---|
| Choose how often your hospital submits data (#2101) | owners with at least one owned hospital without a chosen submission rhythm (`HospitalVoter::EDIT`, `OnboardingStepCatalog::ownedEditableHospitals()`) | the hospital's *Participation* edit page; owners of several hospitals: My Hospitals | every owned hospital has a rhythm; the item then leaves the card |
| More transparency about your data: see and download what the platform stores about you (#1576) | every user | *Settings → Privacy* (`/settings/personal-data`) | – (opened item only) |

The age-group filter (#1041, #1799) and the comparison rule (#1856–#1860) are not items; they are announced in the
release notes.

## Items of v0.3

| Item | Shown to | Action |
|---|---|---|
| Display name: "Choose a display name", or "Your display name: *name*" when one is set (by the user, an administrator or the system) | every user | account settings |
| My Hospitals as an overview | users with clinic access (owner or access grant) | My Hospitals |
| Export allocations in Tools (#1633) | users with the export permission (owner or grant with `Export`, administrators) | the export tool |
| Glossary and data catalog in Help (#1529) | participants (the item also announces the data catalog, which needs `ROLE_PARTICIPANT`; the glossary itself is open to every user since #1541) | glossary |
| Sign-in with a second factor (#1357) | users without two-factor sign-in, when it is available (`TwoFactorAvailability::isAvailable()`) | two-factor settings |
| All settings in one place (incl. notification settings) | every user | settings overview |

Items are listed in this order. Explore showing only the own hospitals (#1566) is not an item; it is announced in
the release notes.

Requesting hospital access is not an item: participants without access already see it in the first dashboard tile
and in onboarding step 1 ([participant onboarding](participant-onboarding.md#step-1-and-the-assignment-request)).

## Opened items

Each item's button is a small form that posts to `POST /whats-new/{releaseKey}/items/{itemKey}/open` (CSRF
`whats_new_open_<release>_<item>`). The endpoint records the first click per user, release and item in
`user_whats_new_item_click` (later clicks change nothing) and redirects to the item's own page. The target comes from
the item as `WhatsNewService` builds it for the user, never from the request, so the endpoint cannot redirect
elsewhere; an unknown item, an item of another release, an item that does not apply to the user, or an account created
after the release gets 404 and nothing is recorded.

The records are read only by the [onboarding overview](onboarding-overview.md) of the administrators. They count as
personal state: the personal data overview lists them (`whats_new_items`), the account removal deletes them
([personal-data-inventory.md](../user/personal-data-inventory.md)). Clicks are recorded since v0.4-beta; the v0.3 card
was shown before that (`WhatsNewService::RELEASES_WITHOUT_CLICK_RECORDS`).

## Adding a release

Keep the items few and important: the card stays until it is hidden, and every release replaces the previous card.

1. Add the release key and its items to `WhatsNewService::RELEASES` (newest first); new item kinds go into
   `WhatsNewItemKey` and `WhatsNewService::buildItem()`, with EN and DE texts `whats_new.items.<key>.*` in the
   `onboarding` domain.
2. Add a migration that inserts the release row:
   `INSERT INTO whats_new_release (release_key, installed_at) VALUES ('v0.5', LOCALTIMESTAMP(0))`.
   Without it the card of that release is never shown.
3. Name the items for the admin overview: `onboarding_overview.whats_new.item.<key>` in the `admin` domain (EN and DE).

## Code locations

| Area | Path |
|---|---|
| Releases, items, visibility, hiding | `src/Onboarding/Application/WhatsNew/WhatsNewService.php` |
| Entities | `src/Onboarding/Domain/Entity/WhatsNewRelease.php`, `UserWhatsNewDismissal.php` |
| Dashboard card | `src/Content/UI/Twig/templates/dashboard/_whats_new_card.html.twig` |
| Hide endpoint | `POST /whats-new/{releaseKey}/dismiss` (CSRF `whats_new_dismiss_<key>`) |
| Open endpoint | `POST /whats-new/{releaseKey}/items/{itemKey}/open` (CSRF `whats_new_open_<release>_<item>`) |
| Opened items | `src/Onboarding/Domain/Entity/UserWhatsNewItemClick.php` (`user_whats_new_item_click`) |
