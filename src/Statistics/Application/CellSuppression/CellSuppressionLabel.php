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

    /** @var array<string, array<string, string>> locale => text of a hidden cell => explanation */
    private array $explanations = [];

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

    /**
     * The short form of a text from label() for a narrow column ("< 3 KH"), or null when the text has none.
     */
    public function shortForm(string $label): ?string
    {
        foreach ([ScopePrivacyPolicy::MIN_HOSPITALS_PER_CELL, ScopePrivacyPolicy::MIN_HOSPITALS_FOR_LOCATION_MEASURES] as $minHospitals) {
            if ($label === $this->translator->trans('stats.cell_suppression.hospitals', ['min_hospitals' => $minHospitals], 'statistics')) {
                return $this->translator->trans('stats.cell_suppression.hospitals.short', ['min_hospitals' => $minHospitals], 'statistics');
            }
        }

        if ($label !== $this->translator->trans('stats.cell_suppression.complementary', [], 'statistics')) {
            return null;
        }

        // The English text is already short.
        $short = $this->translator->trans('stats.cell_suppression.complementary.short', [], 'statistics');

        return $short === $label ? null : $short;
    }

    /**
     * The reason behind a text of label() as a sentence, for the symbol in tables (#3329), or null when the
     * text is not one of a hidden cell.
     */
    public function explanation(string $label): ?string
    {
        $locale = $this->translator->getLocale();
        $this->explanations[$locale] ??= $this->explanationsByText();

        return $this->explanations[$locale][$label] ?? null;
    }

    /**
     * @return array<string, string>
     */
    private function explanationsByText(): array
    {
        $explanations = [];
        foreach ([
            ['cases', ['min_cases' => ScopePrivacyPolicy::MIN_CASES_PER_CELL]],
            ['hospitals', ['min_hospitals' => ScopePrivacyPolicy::MIN_HOSPITALS_PER_CELL]],
            ['hospitals', ['min_hospitals' => ScopePrivacyPolicy::MIN_HOSPITALS_FOR_LOCATION_MEASURES]],
            ['complementary', []],
        ] as [$key, $parameters]) {
            $text = $this->translator->trans('stats.cell_suppression.'.$key, $parameters, 'statistics');
            $explanations[$text] = $this->translator->trans('stats.cell_suppression.explanation.'.$key, $parameters, 'statistics');
        }

        return $explanations;
    }

    public function wasUsed(): bool
    {
        return $this->used;
    }

    #[\Override]
    public function reset(): void
    {
        $this->used = false;
        $this->explanations = [];
    }
}
