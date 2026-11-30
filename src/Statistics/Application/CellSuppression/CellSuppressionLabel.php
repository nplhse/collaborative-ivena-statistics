<?php

declare(strict_types=1);

namespace App\Statistics\Application\CellSuppression;

use App\Statistics\Application\ScopePrivacyPolicy;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The text shown instead of a hidden cell's number, in tables, chart data and CSV exports (#1858).
 */
final readonly class CellSuppressionLabel
{
    public function __construct(
        private TranslatorInterface $translator,
    ) {
    }

    public function label(CellSuppressionReason $reason): string
    {
        return $this->translator->trans('stats.cell_suppression.'.$reason->value, [
            'min_cases' => ScopePrivacyPolicy::MIN_CASES_PER_CELL,
            'min_hospitals' => ScopePrivacyPolicy::MIN_HOSPITALS_PER_CELL,
        ], 'statistics');
    }
}
