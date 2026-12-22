<?php

declare(strict_types=1);

namespace App\Onboarding\Application;

use App\Allocation\Application\Allocations\AllocationListHospitalScopeResolver;
use App\Allocation\Application\Service\HospitalPermissionAccess;
use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Entity\HospitalAssignmentRequest;
use App\Allocation\Domain\Enum\HospitalAssignmentRequestStatus;
use App\Allocation\Domain\Enum\HospitalPermission;
use App\Allocation\Infrastructure\Repository\HospitalAssignmentRequestRepository;
use App\Import\Application\Service\ImportUploadTargets;
use App\Import\Domain\Enum\ImportType;
use App\Onboarding\Application\Dto\ClinicAccessState;
use App\Onboarding\Application\Dto\OnboardingStepView;
use App\Onboarding\Domain\Enum\ClinicAccessStatus;
use App\Onboarding\Domain\Enum\OnboardingStepKey;
use App\Onboarding\Domain\Enum\SubmissionRhythmStatus;
use App\Allocation\Domain\Enum\SubmissionRhythm;
use App\User\Domain\Entity\User;
use App\User\Domain\Security\UserRole;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;
use Symfony\Component\Translation\TranslatableMessage;

final readonly class OnboardingStepCatalog
{
    public function __construct(
        private HospitalPermissionAccess $hospitalPermissionAccess,
        private ImportUploadTargets $uploadTargets,
        private UrlGeneratorInterface $urlGenerator,
        private HospitalAssignmentRequestRepository $assignmentRequests,
        private RoleHierarchyInterface $roleHierarchy,
    ) {
    }

    /**
     * @param array<string, bool> $persistedCompleted keyed by step value
     *
     * @return list<OnboardingStepView>
     */
    public function buildStepsForUser(User $user, array $persistedCompleted): array
    {
        if (!$this->isParticipant($user)) {
            return [];
        }

        $hasClinicAccess = $this->hasClinicAccess($user);
        $hasImportPermission = $this->hasImportPermission($user);
        $hasStatisticsPermission = $this->hasStatisticsPermission($user);
        $ownsHospitals = $user->getHospitals()->count() > 0;
        $ownedEditableHospitals = $this->ownedEditableHospitals($user);
        $submissionRhythm = $this->submissionRhythmStatus($ownedEditableHospitals);

        $steps = [];
        $position = 0;

        foreach (OnboardingStepKey::orderedCases() as $stepKey) {
            if (!OnboardingStepRules::isApplicable($stepKey, $submissionRhythm)) {
                continue;
            }

            ++$position;
            $isActionable = OnboardingStepRules::isAvailable(
                $stepKey,
                $hasClinicAccess,
                $hasImportPermission,
                $hasStatisticsPermission,
                $submissionRhythm,
                $persistedCompleted,
            );
            $isAutoCompleted = OnboardingStepRules::isAutoCompleted($stepKey, $hasClinicAccess, $submissionRhythm);
            $isCompleted = OnboardingStepRules::isCompleted($stepKey, $hasClinicAccess, $submissionRhythm, $persistedCompleted);

            if (OnboardingStepKey::RequestClinicAccess === $stepKey && $isActionable) {
                $steps[] = $this->buildRequestClinicAccessStep($this->resolveRequestState($user));

                continue;
            }

            $steps[] = new OnboardingStepView(
                key: $stepKey,
                position: $position,
                title: new TranslatableMessage($this->titleKey($stepKey), domain: 'onboarding'),
                description: new TranslatableMessage($this->descriptionKey($stepKey), domain: 'onboarding'),
                isCompleted: $isCompleted,
                isAutoCompleted: $isAutoCompleted,
                isActionable: $isActionable,
                actionUrl: $isActionable ? $this->resolveActionUrl($stepKey, $ownsHospitals, $ownedEditableHospitals) : null,
                actionType: 'link',
            );
        }

        return $steps;
    }

    /**
     * Clinic access of a participant: owner or access grant with VIEW, otherwise the state of the current hospital
     * assignment request (#1483).
     */
    public function resolveClinicAccessState(User $user): ClinicAccessState
    {
        if ($this->hasClinicAccess($user)) {
            return new ClinicAccessState(ClinicAccessStatus::Granted);
        }

        return $this->resolveRequestState($user);
    }

    public function hasClinicAccess(User $user): bool
    {
        return [] !== $this->hospitalPermissionAccess->resolveHospitalIdsWithPermission(
            $user,
            HospitalPermission::View,
        );
    }

    /**
     * Hospitals the user owns and may edit (HospitalVoter::EDIT), for the submission rhythm item of the "What's new
     * for you" card (#2477).
     *
     * @return list<Hospital>
     */
    public function ownedEditableHospitals(User $user): array
    {
        return array_values(array_filter(
            $user->getHospitals()->toArray(),
            fn (Hospital $hospital): bool => $this->hospitalPermissionAccess->canEditHospital($user, $hospital),
        ));
    }

    public function resolveSubmissionRhythmStatus(User $user): SubmissionRhythmStatus
    {
        return $this->submissionRhythmStatus($this->ownedEditableHospitals($user));
    }

    public function hasExportPermission(User $user): bool
    {
        return [] !== $this->hospitalPermissionAccess->resolveHospitalIdsWithPermission(
            $user,
            HospitalPermission::Export,
        );
    }

    public function hasStatisticsPermission(User $user): bool
    {
        return [] !== $this->hospitalPermissionAccess->resolveHospitalIdsWithPermission(
            $user,
            HospitalPermission::Statistics,
        );
    }

    public function hasImportPermission(User $user): bool
    {
        // "Start your first import" leads to an allocation import (#1351).
        return $this->uploadTargets->canUpload($user, ImportType::ALLOCATION);
    }

    /**
     * @param array<string, bool> $persistedCompleted keyed by step value
     */
    public function isStepAvailableForUser(User $user, OnboardingStepKey $stepKey, array $persistedCompleted = []): bool
    {
        if (!$this->isParticipant($user)) {
            return false;
        }

        return OnboardingStepRules::isAvailable(
            $stepKey,
            $this->hasClinicAccess($user),
            $this->hasImportPermission($user),
            $this->hasStatisticsPermission($user),
            $this->resolveSubmissionRhythmStatus($user),
            $persistedCompleted,
        );
    }

    /**
     * Follows the role hierarchy like `#[IsGranted('ROLE_PARTICIPANT')]`, so an administrator without a stored
     * participant role gets onboarding too (#1911).
     */
    public function isParticipant(User $user): bool
    {
        return \in_array(UserRole::PARTICIPANT, $this->roleHierarchy->getReachableRoleNames($user->getRoles()), true);
    }

    /**
     * @param list<Hospital> $ownedEditableHospitals
     */
    private function submissionRhythmStatus(array $ownedEditableHospitals): SubmissionRhythmStatus
    {
        if ([] === $ownedEditableHospitals) {
            return SubmissionRhythmStatus::NotApplicable;
        }

        foreach ($ownedEditableHospitals as $hospital) {
            if (!$hospital->getSubmissionRhythm() instanceof SubmissionRhythm) {
                return SubmissionRhythmStatus::Missing;
            }
        }

        return SubmissionRhythmStatus::Chosen;
    }

    private function resolveRequestState(User $user): ClinicAccessState
    {
        $request = $this->assignmentRequests->findCurrentForRequester($user);
        if (!$request instanceof HospitalAssignmentRequest) {
            return new ClinicAccessState(ClinicAccessStatus::NoRequest);
        }

        $status = match ($request->getStatus()) {
            HospitalAssignmentRequestStatus::Pending => ClinicAccessStatus::Pending,
            HospitalAssignmentRequestStatus::Rejected => ClinicAccessStatus::Rejected,
            // Withdrawn, or approved and the access was removed later: the participant asks again.
            HospitalAssignmentRequestStatus::Withdrawn, HospitalAssignmentRequestStatus::Approved => ClinicAccessStatus::NoRequest,
        };

        if (ClinicAccessStatus::NoRequest === $status) {
            return new ClinicAccessState($status);
        }

        return new ClinicAccessState(
            $status,
            $request->getHospital()?->getName() ?? $request->getRequestedHospitalName(),
            $this->urlGenerator->generate('app_hospital_assignment_request_index', [
                '_fragment' => 'request-'.$request->getPublicIdString(),
            ]),
        );
    }

    private function buildRequestClinicAccessStep(ClinicAccessState $clinicAccess): OnboardingStepView
    {
        $stepKey = OnboardingStepKey::RequestClinicAccess;
        $formUrl = $this->urlGenerator->generate('app_hospital_assignment_request_new');
        $hospitalParameters = ['hospital' => $clinicAccess->hospitalLabel ?? ''];

        [$description, $actionUrl, $actionLabel, $secondaryActionUrl, $secondaryActionLabel] = match ($clinicAccess->status) {
            ClinicAccessStatus::Pending => [
                new TranslatableMessage('onboarding.steps.request_clinic_access.pending.description', $hospitalParameters, 'onboarding'),
                $clinicAccess->requestUrl,
                new TranslatableMessage('onboarding.steps.request_clinic_access.pending.action', domain: 'onboarding'),
                null,
                null,
            ],
            ClinicAccessStatus::Rejected => [
                new TranslatableMessage('onboarding.steps.request_clinic_access.rejected.description', $hospitalParameters, 'onboarding'),
                $clinicAccess->requestUrl,
                new TranslatableMessage('onboarding.steps.request_clinic_access.rejected.action', domain: 'onboarding'),
                $formUrl,
                new TranslatableMessage('onboarding.steps.request_clinic_access.rejected.retry', domain: 'onboarding'),
            ],
            ClinicAccessStatus::NoRequest, ClinicAccessStatus::Granted => [
                new TranslatableMessage($this->descriptionKey($stepKey), domain: 'onboarding'),
                $formUrl,
                null,
                null,
                null,
            ],
        };

        return new OnboardingStepView(
            key: $stepKey,
            position: $stepKey->position(),
            title: new TranslatableMessage($this->titleKey($stepKey), domain: 'onboarding'),
            description: $description,
            isCompleted: false,
            isAutoCompleted: false,
            isActionable: true,
            actionUrl: $actionUrl,
            actionType: 'link',
            actionLabel: $actionLabel,
            secondaryActionUrl: $secondaryActionUrl,
            secondaryActionLabel: $secondaryActionLabel,
            canMarkComplete: false,
            clinicAccess: $clinicAccess,
        );
    }

    /**
     * @param list<Hospital> $ownedEditableHospitals
     */
    private function resolveActionUrl(OnboardingStepKey $stepKey, bool $ownsHospitals, array $ownedEditableHospitals): string
    {
        return match ($stepKey) {
            // Built with its request state in buildRequestClinicAccessStep() (#975, #1483).
            OnboardingStepKey::RequestClinicAccess => $this->urlGenerator->generate('app_hospital_assignment_request_new'),
            OnboardingStepKey::VerifyOwnClinic => $ownsHospitals
                ? $this->urlGenerator->generate('app_hospitals_index')
                : $this->urlGenerator->generate('app_explore_hospital_list'),
            // Like the submission rhythm item of the "What's new for you" card (#2477).
            OnboardingStepKey::ChooseSubmissionRhythm => 1 === \count($ownedEditableHospitals)
                ? $this->urlGenerator->generate('app_hospitals_edit_participation', ['id' => $ownedEditableHospitals[0]->getId()])
                : $this->urlGenerator->generate('app_hospitals_index'),
            OnboardingStepKey::StartFirstImport => $this->urlGenerator->generate('app_import_new'),
            OnboardingStepKey::ViewExploreData => $this->urlGenerator->generate('app_explore_allocation_list', [
                'hospitalFilter' => AllocationListHospitalScopeResolver::SCOPE_MY_HOSPITALS,
            ]),
            OnboardingStepKey::ViewOverviewStatistics => $this->urlGenerator->generate('app_stats_dashboard'),
        };
    }

    private function titleKey(OnboardingStepKey $stepKey): string
    {
        return match ($stepKey) {
            OnboardingStepKey::RequestClinicAccess => 'onboarding.steps.request_clinic_access.title',
            OnboardingStepKey::VerifyOwnClinic => 'onboarding.steps.verify_own_clinic.title',
            OnboardingStepKey::ChooseSubmissionRhythm => 'onboarding.steps.choose_submission_rhythm.title',
            OnboardingStepKey::StartFirstImport => 'onboarding.steps.start_first_import.title',
            OnboardingStepKey::ViewExploreData => 'onboarding.steps.view_explore_data.title',
            OnboardingStepKey::ViewOverviewStatistics => 'onboarding.steps.view_overview_statistics.title',
        };
    }

    private function descriptionKey(OnboardingStepKey $stepKey): string
    {
        return match ($stepKey) {
            OnboardingStepKey::RequestClinicAccess => 'onboarding.steps.request_clinic_access.description',
            OnboardingStepKey::VerifyOwnClinic => 'onboarding.steps.verify_own_clinic.description',
            OnboardingStepKey::ChooseSubmissionRhythm => 'onboarding.steps.choose_submission_rhythm.description',
            OnboardingStepKey::StartFirstImport => 'onboarding.steps.start_first_import.description',
            OnboardingStepKey::ViewExploreData => 'onboarding.steps.view_explore_data.description',
            OnboardingStepKey::ViewOverviewStatistics => 'onboarding.steps.view_overview_statistics.description',
        };
    }
}
