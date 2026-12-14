<?php

declare(strict_types=1);

namespace App\Statistics\Application;

/**
 * Decides whether a cross-hospital result may be shown to a non-admin viewer (#1547, D11, #1857).
 *
 * Input is the result after all filters and the period: cases per contributing hospital. A result that only
 * contains the viewer's own hospitals is always shown. Otherwise it needs at least three contributing hospitals,
 * at least two of them foreign, and the largest foreign hospital may hold at most 85 % of the foreign cases.
 */
final class ComparisonPrivacyRule
{
    /**
     * @param array<int, int> $casesByHospital hospital id => number of cases (hospitals without cases may be omitted)
     * @param list<int>       $ownHospitalIds
     */
    public static function isShown(array $casesByHospital, array $ownHospitalIds): bool
    {
        $contributing = array_filter($casesByHospital, static fn (int $cases): bool => $cases > 0);
        $foreign = array_diff_key($contributing, array_flip($ownHospitalIds));

        if ([] === $foreign) {
            return true;
        }

        if (\count($contributing) < ScopePrivacyPolicy::MIN_HOSPITALS
            || \count($foreign) < ScopePrivacyPolicy::MIN_FOREIGN_HOSPITALS) {
            return false;
        }

        // Integer comparison avoids float rounding at the boundary: max / total <= 85 / 100.
        $maxShare = (int) round(ScopePrivacyPolicy::MAX_FOREIGN_HOSPITAL_SHARE * 100.0);

        return max($foreign) * 100 <= (int) array_sum($foreign) * $maxShare;
    }
}
