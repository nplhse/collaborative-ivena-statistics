<?php

declare(strict_types=1);

namespace App\Statistics\Application\CellSuppression;

use App\Statistics\Application\ScopePrivacyPolicy;
use Symfony\Contracts\Service\ResetInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The text shown instead of a hidden cell's number, in tables, chart data and CSV exports (#1858). It remembers for
 * the request whether a cell was hidden, so a page can explain the texts once.
 */
final class CellSuppressionLabel implements ResetInterface
{
    private bool $used = false;

    public function __construct(
        private readonly TranslatorInterface $translator,
    ) {
    }

    public function label(CellSuppressionReason $reason): string
    {
        $this->used = true;

        // The location-measure minimum reuses the hospitals text with its own number (#2821).
        $minHospitals = CellSuppressionReason::LocationMeasures === $reason
            ? ScopePrivacyPolicy::MIN_HOSPITALS_FOR_LOCATION_MEASURES
            : ScopePrivacyPolicy::MIN_HOSPITALS_PER_CELL;
        $key = CellSuppressionReason::LocationMeasures === $reason ? CellSuppressionReason::Hospitals->value : $reason->value;

        return $this->translator->trans('stats.cell_suppression.'.$key, [
            'min_cases' => ScopePrivacyPolicy::MIN_CASES_PER_CELL,
            'min_hospitals' => $minHospitals,
        ], 'statistics');
    }

    /**
     * The text shown instead of a mean, median or percentile whose values fail the rule (#2869): "< 10 values",
     * "< 3 hospitals with values". It differs from the case texts, because the case count next to it can be shown.
     */
    public function observationsLabel(CellSuppressionReason $reason): string
    {
        $this->used = true;

        return $this->translator->trans('stats.cell_suppression.observations.'.(CellSuppressionReason::Cases === $reason ? 'cases' : 'hospitals'), [
            'min_cases' => ScopePrivacyPolicy::MIN_CASES_PER_CELL,
            'min_hospitals' => ScopePrivacyPolicy::MIN_HOSPITALS_PER_CELL,
        ], 'statistics');
    }

    public function wasUsed(): bool
    {
        return $this->used;
    }

    #[\Override]
    public function reset(): void
    {
        $this->used = false;
    }
}
