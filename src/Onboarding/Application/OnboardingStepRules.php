<?php

declare(strict_types=1);

namespace App\Onboarding\Application;

use App\Onboarding\Domain\Enum\OnboardingStepKey;
use App\Onboarding\Domain\Enum\SubmissionRhythmStatus;

/**
 * When an onboarding step can be done and when it counts as done, decided from the participant's access and the
 * stored completions alone. OnboardingStepCatalog looks the access up and builds the views.
 *
 * - Requesting clinic access is open as long as there is no clinic access, and completes only through access (#1483).
 * - Choosing the submission rhythm applies only to owners of a hospital they may edit (#2204). It completes when every
 *   such hospital has a rhythm, when the participant marks it done, or when a later step is already done: a
 *   participant who was further along before the step was added is not sent back.
 * - Every other step needs all previous steps done and its permission: clinic access to verify the clinic, the
 *   allocation import to start an import (#1351), the statistics permission for the overview; exploring needs none.
 */
final class OnboardingStepRules
{
    /**
     * @param array<string, bool> $persistedCompleted keyed by step value
     */
    public static function isAvailable(
        OnboardingStepKey $stepKey,
        bool $hasClinicAccess,
        bool $hasImportPermission,
        bool $hasStatisticsPermission,
        SubmissionRhythmStatus $submissionRhythm,
        array $persistedCompleted,
    ): bool {
        return match ($stepKey) {
            OnboardingStepKey::RequestClinicAccess => !$hasClinicAccess,
            default => self::isApplicable($stepKey, $submissionRhythm)
                && self::arePreviousStepsCompleted($stepKey, $hasClinicAccess, $submissionRhythm, $persistedCompleted)
                && self::meetsStepPermission(
                    $stepKey,
                    $hasClinicAccess,
                    $hasImportPermission,
                    $hasStatisticsPermission,
                ),
        };
    }

    /**
     * Whether the step concerns the participant at all; a step that does not is left out of the card.
     */
    public static function isApplicable(OnboardingStepKey $stepKey, SubmissionRhythmStatus $submissionRhythm): bool
    {
        return OnboardingStepKey::ChooseSubmissionRhythm !== $stepKey
            || SubmissionRhythmStatus::NotApplicable !== $submissionRhythm;
    }

    public static function isAutoCompleted(
        OnboardingStepKey $stepKey,
        bool $hasClinicAccess,
        SubmissionRhythmStatus $submissionRhythm,
    ): bool {
        return match ($stepKey) {
            OnboardingStepKey::RequestClinicAccess => $hasClinicAccess,
            OnboardingStepKey::ChooseSubmissionRhythm => SubmissionRhythmStatus::Chosen === $submissionRhythm,
            default => false,
        };
    }

    /**
     * A step that does not apply counts as done, so the steps after it open.
     *
     * @param array<string, bool> $persistedCompleted keyed by step value
     */
    public static function isCompleted(
        OnboardingStepKey $stepKey,
        bool $hasClinicAccess,
        SubmissionRhythmStatus $submissionRhythm,
        array $persistedCompleted,
    ): bool {
        return !self::isApplicable($stepKey, $submissionRhythm)
            || self::isAutoCompleted($stepKey, $hasClinicAccess, $submissionRhythm)
            || self::isPersistedCompleted($stepKey, $persistedCompleted)
            || (OnboardingStepKey::ChooseSubmissionRhythm === $stepKey && self::isLaterStepPersisted($stepKey, $persistedCompleted));
    }

    private static function meetsStepPermission(
        OnboardingStepKey $stepKey,
        bool $hasClinicAccess,
        bool $hasImportPermission,
        bool $hasStatisticsPermission,
    ): bool {
        return match ($stepKey) {
            OnboardingStepKey::VerifyOwnClinic => $hasClinicAccess,
            // Applies only to owners (isApplicable()).
            OnboardingStepKey::ChooseSubmissionRhythm => true,
            OnboardingStepKey::StartFirstImport => $hasImportPermission,
            OnboardingStepKey::ViewExploreData => true,
            OnboardingStepKey::ViewOverviewStatistics => $hasStatisticsPermission,
            OnboardingStepKey::RequestClinicAccess => false,
        };
    }

    /**
     * @param array<string, bool> $persistedCompleted keyed by step value
     */
    private static function arePreviousStepsCompleted(
        OnboardingStepKey $stepKey,
        bool $hasClinicAccess,
        SubmissionRhythmStatus $submissionRhythm,
        array $persistedCompleted,
    ): bool {
        foreach (OnboardingStepKey::orderedCases() as $priorStepKey) {
            if ($priorStepKey === $stepKey) {
                break;
            }

            if (!self::isCompleted($priorStepKey, $hasClinicAccess, $submissionRhythm, $persistedCompleted)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, bool> $persistedCompleted keyed by step value
     */
    private static function isLaterStepPersisted(OnboardingStepKey $stepKey, array $persistedCompleted): bool
    {
        foreach (OnboardingStepKey::orderedCases() as $laterStepKey) {
            if ($laterStepKey->position() > $stepKey->position() && self::isPersistedCompleted($laterStepKey, $persistedCompleted)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A stored completion of the request step from before #1483 is ignored, otherwise a participant without access
     * would see only locked steps.
     *
     * @param array<string, bool> $persistedCompleted keyed by step value
     */
    private static function isPersistedCompleted(OnboardingStepKey $stepKey, array $persistedCompleted): bool
    {
        if (OnboardingStepKey::RequestClinicAccess === $stepKey) {
            return false;
        }

        return $persistedCompleted[$stepKey->value] ?? false;
    }
}
