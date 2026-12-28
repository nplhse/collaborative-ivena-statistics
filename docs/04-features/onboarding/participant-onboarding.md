# Participant onboarding (dashboard)

Alpha onboarding for users with `ROLE_PARTICIPANT`: a dashboard card guides new participants through six steps until all are completed (five for participants who own no hospital, see step 3). The role check follows the role hierarchy everywhere (controller guard, step catalog, card), so an administrator without a stored `ROLE_PARTICIPANT` gets the onboarding too (#1911).

## Steps

1. Request clinic access (the hospital assignment request form, [#975](../allocation/hospital-assignment-requests.md))
2. Review own clinic
3. Choose the submission rhythm (owners only, [#2204](#step-3-and-the-submission-rhythm))
4. Start first import (CSV or `.txt` export; not Excel — see [import-pipeline.md](../import/import-pipeline.md#upload-validation))
5. Browse imported allocations in Explore (links to `/explore/allocation?hospitalFilter=my_hospitals`)
6. Open statistics overview

Explore requires `ROLE_PARTICIPANT` and shows only allocations of the participant's own hospitals ([ADR 044](../../02-architecture/decisions/044-explore-restricted-to-own-hospitals.md)); the onboarding link opens it with “My hospitals”.

Step availability is **strictly sequential**: a step becomes actionable only after all previous steps are completed. Users unlock the next step by marking the current one complete on the dashboard card; there is no automatic check yet for whether an import actually exists.

## Step 1 and the assignment request

Step 1 completes only through clinic access: the user owns a hospital or holds an access grant with `VIEW`. It cannot be marked complete by hand (`POST …/request_clinic_access/complete` returns 403), and a completion stored before #1483 is ignored while the user has no access, so nobody ends up with only locked steps.

Until then the step shows the user's current hospital assignment request (`OnboardingStepCatalog::resolveClinicAccessState()`; the newest pending request, otherwise the newest request):

| State | Step shows | Links |
|---|---|---|
| No request (or the latest was withdrawn, or approved and the access removed later) | the request text | request form |
| Pending | badge "Pending", hospital name | the request on "My requests" (`/hospitals/requests#request-<public id>`) |
| Rejected | badge "Rejected", hospital name; not the reviewer's message | the request, and a new request |

The same state decides the first action tile of the dashboard: "View your hospitals" with clinic access, otherwise "Request hospital assignment", "Request under review" or "Request rejected", each linking like the step. The reason for a rejection is shown only on the request page.

Step-specific permissions still apply (for example, import or statistics rights on at least one hospital). Completed steps are stored in `user_onboarding_step`.

## Step 3 and the submission rhythm

Step 3 asks the owner to choose the submission rhythm of their hospitals ([ADR 051](../../02-architecture/decisions/051-chosen-submission-rhythm.md), #2204). It links to the participation page of the hospital (`/hospitals/{id}/edit/participation`), or to "My hospitals" for owners of several hospitals, like the item of the "What's new for you" card (#2477).

- The step applies to participants who own a hospital they may edit (`HospitalVoter::EDIT`). Participants with only an access grant do not see it, and their steps are numbered 1 to 5.
- It completes by itself once every such hospital has a rhythm (`SubmissionRhythmStatus::Chosen`). Nothing is stored for this; the card checks the hospitals each time.
- The rhythm is optional, so the participant can also mark the step complete without choosing one. Like every other step, only the completion is stored in `user_onboarding_step`, not why no rhythm was chosen. The rhythm of the hospital stays "not chosen".
- A participant who had already marked a later step complete before the step was added (import, Explore or statistics) counts the step as done, so the card does not come back for them. Owners whose account existed before the v0.4 release are asked by the "What's new for you" card instead.

## Code locations

| Area | Path |
|---|---|
| Domain / application | `src/Onboarding/` |
| Dashboard card | `src/Content/UI/Twig/templates/dashboard/_onboarding_card.html.twig` |
| Complete step endpoint | `POST /onboarding/steps/{stepKey}/complete` |
| Admin overview | [onboarding-overview.md](onboarding-overview.md) |
