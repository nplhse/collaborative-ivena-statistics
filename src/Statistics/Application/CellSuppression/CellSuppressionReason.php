<?php

declare(strict_types=1);

namespace App\Statistics\Application\CellSuppression;

/**
 * Why a cell of a cross-hospital result is shown without its number (#1858).
 */
enum CellSuppressionReason: string
{
    /** Fewer than {@see \App\Statistics\Application\ScopePrivacyPolicy::MIN_CASES_PER_CELL} cases: "< 10". */
    case Cases = 'cases';

    /** Too few contributing or foreign hospitals: "< 3 hospitals". */
    case Hospitals = 'hospitals';

    /** Hidden as well, so that a single hidden cell cannot be recovered from the total by subtraction. */
    case Complementary = 'complementary';
}
