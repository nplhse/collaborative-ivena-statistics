<?php

declare(strict_types=1);

namespace App\Onboarding\Application;

use App\Onboarding\Domain\Enum\OnboardingStepKey;

/**
 * When an onboarding step can be done and when it counts as done, decided from the participant's access and the
 * stored completions alone. OnboardingStepCatalog looks the access up and builds the views.
 *
 * - Requesting clinic access is open as long as there is no clinic access, and completes only through access (#1483).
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
        array $persistedCompleted,
    ): bool {
        return match ($stepKey) {
            OnboardingStepKey::RequestClinicAccess => !$hasClinicAccess,
            default => self::arePreviousStepsCompleted($stepKey, $persistedCompleted, $hasClinicAccess)
                && self::meetsStepPermission(
                    $stepKey,
                    $hasClinicAccess,
                    $hasImportPermission,
                    $hasStatisticsPermission,
                ),
        };
    }

    public static function isAutoCompleted(OnboardingStepKey $stepKey, bool $hasClinicAccess): bool
    {
        return OnboardingStepKey::RequestClinicAccess === $stepKey && $hasClinicAccess;
    }

    /**
     * @param array<string, bool> $persistedCompleted keyed by step value
     */
    public static function isCompleted(OnboardingStepKey $stepKey, bool $hasClinicAccess, array $persistedCompleted): bool
    {
        return self::isAutoCompleted($stepKey, $hasClinicAccess) || self::isPersistedCompleted($stepKey, $persistedCompleted);
    }

    private static function meetsStepPermission(
        OnboardingStepKey $stepKey,
        bool $hasClinicAccess,
        bool $hasImportPermission,
        bool $hasStatisticsPermission,
    ): bool {
        return match ($stepKey) {
            OnboardingStepKey::VerifyOwnClinic => $hasClinicAccess,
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
        array $persistedCompleted,
        bool $hasClinicAccess,
    ): bool {
        foreach (OnboardingStepKey::orderedCases() as $priorStepKey) {
            if ($priorStepKey === $stepKey) {
                break;
            }

            if (!self::isCompleted($priorStepKey, $hasClinicAccess, $persistedCompleted)) {
                return false;
            }
        }

        return true;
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
