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

        return $this->translator->trans('stats.cell_suppression.'.$reason->value, [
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
