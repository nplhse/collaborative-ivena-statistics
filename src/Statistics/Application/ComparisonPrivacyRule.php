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

    /**
     * Applies the rule to the scope and then to its remainder against all assignments (ADR 058): the remainder must
     * pass the rule as a result of its own. A result to which only own hospitals contribute skips the remainder: the
     * remainder holds the same foreign hospitals as all assignments, which is checked as a result of its own.
     *
     * @param array<int, array{scope: int, all: int}> $cases          hospital id => cases in the scope and in all assignments
     * @param list<int>                               $ownHospitalIds
     *
     * @return bool|null null when a hospital has more cases in the scope than in all assignments (an invalid remainder)
     */
    public static function isShownWithRemainder(array $cases, array $ownHospitalIds): ?bool
    {
        $inScope = array_map(static fn (array $counts): int => $counts['scope'], $cases);
        if (!self::isShown($inScope, $ownHospitalIds)) {
            return false;
        }

        if ([] === array_diff_key(array_filter($inScope), array_flip($ownHospitalIds))) {
            return true;
        }

        $remainder = array_map(static fn (array $counts): int => $counts['all'] - $counts['scope'], $cases);
        if ([] !== array_filter($remainder, static fn (int $count): bool => $count < 0)) {
            return null;
        }

        return self::isShown($remainder, $ownHospitalIds);
    }
}
