<?php

declare(strict_types=1);

namespace App\Statistics\Application\Insights;

use App\Shared\Application\Locale\LocaleNumberFormat;
use App\Shared\Application\Locale\ShareFormatter;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkDistribution;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkDistributionBucket;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkMetric;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkMetricFormat;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkMetricKey;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class HospitalInsightSelector
{
    private const float BASELINE_RATIO_HIGH = 1.1;

    private const float BASELINE_RATIO_LOW = 0.9;

    public const float VOLUME_CHANGE_THRESHOLD = 5.0;

    public function __construct(
        private TranslatorInterface $translator,
        private ShareFormatter $shareFormatter,
    ) {
    }

    /**
     * @param list<BenchmarkMetric> $metrics
     * @param string                $periodUnit month, quarter or year of the reporting period (#2101): names the
     *                                          comparison period of the volume insights
     *
     * @return list<HospitalInsight>
     */
    public function select(
        ?float $allocationMomPercent,
        ?float $allocationYoyPercent,
        array $metrics,
        BenchmarkDistribution $indicationMix,
        ?float $rejectionRateDeltaPp,
        string $benchmarkingUrl,
        string $baselinePeriodLabel,
        string $reportingPeriodLabel,
        ?string $locale = null,
        ?string $rejectionRateNote = null,
        string $periodUnit = 'month',
    ): array {
        $candidates = [];

        if (null !== $allocationYoyPercent && abs($allocationYoyPercent) >= self::VOLUME_CHANGE_THRESHOLD) {
            $candidates[] = new HospitalInsight(
                $this->trans('monthly_reminder.insight.volume_yoy.title', [], $locale),
                $this->trans('monthly_reminder.insight.volume_yoy.body', [
                    'percent' => $this->formatSignedPercent($allocationYoyPercent, $locale),
                    'unit' => $periodUnit,
                ], $locale),
                $allocationYoyPercent >= 0 ? HospitalInsightTrend::Up : HospitalInsightTrend::Down,
                favourable: $allocationYoyPercent >= 0,
            );
        } elseif (null !== $allocationMomPercent && abs($allocationMomPercent) >= self::VOLUME_CHANGE_THRESHOLD) {
            $candidates[] = new HospitalInsight(
                $this->trans('monthly_reminder.insight.volume_mom.title', ['unit' => $periodUnit], $locale),
                $this->trans('monthly_reminder.insight.volume_mom.body', [
                    'percent' => $this->formatSignedPercent($allocationMomPercent, $locale),
                    'unit' => $periodUnit,
                ], $locale),
                $allocationMomPercent >= 0 ? HospitalInsightTrend::Up : HospitalInsightTrend::Down,
                favourable: $allocationMomPercent >= 0,
            );
        }

        foreach ($metrics as $metric) {
            $insight = $this->baselineMetricInsight(
                $metric,
                $benchmarkingUrl,
                $baselinePeriodLabel,
                $reportingPeriodLabel,
                $locale,
            );
            if ($insight instanceof HospitalInsight) {
                $candidates[] = $insight;
            }
        }

        $indicationInsight = $this->indicationInsight(
            $indicationMix,
            $benchmarkingUrl,
            $baselinePeriodLabel,
            $reportingPeriodLabel,
            $locale,
        );
        if ($indicationInsight instanceof HospitalInsight) {
            $candidates[] = $indicationInsight;
        }

        if (null !== $rejectionRateDeltaPp && $rejectionRateDeltaPp <= -1.0) {
            $candidates[] = new HospitalInsight(
                $this->trans('monthly_reminder.insight.quality.title', [], $locale),
                $this->trans('monthly_reminder.insight.quality.body', [
                    'delta' => LocaleNumberFormat::decimal(abs($rejectionRateDeltaPp), 1, $this->locale($locale)),
                ], $locale),
                HospitalInsightTrend::Up,
                note: $rejectionRateNote,
                favourable: true,
            );
        }

        return \array_slice($candidates, 0, 3);
    }

    private function baselineMetricInsight(
        BenchmarkMetric $metric,
        string $benchmarkingUrl,
        string $baselinePeriodLabel,
        string $reportingPeriodLabel,
        ?string $locale,
    ): ?HospitalInsight {
        if (BenchmarkMetricFormat::Percent !== $metric->format) {
            return null;
        }

        // A period without cases has no rate, not a rate of 0 % (#1252, #1788).
        $primaryValue = $metric->primaryValue;
        $comparisonValue = $metric->comparisonValue;
        $absoluteDelta = $metric->absoluteDelta;
        if ($metric->comparisonDenominator <= 0 || null === $primaryValue || null === $comparisonValue || null === $absoluteDelta) {
            return null;
        }

        $ratio = $metric->ratio;
        if (null === $ratio) {
            // Baseline 0 % (#1252): no ratio. Only a positive value is a change worth a hint.
            if ($primaryValue <= 0.0) {
                return null;
            }
        } elseif ($ratio < self::BASELINE_RATIO_HIGH && $ratio > self::BASELINE_RATIO_LOW) {
            return null;
        }

        $key = match ($metric->key) {
            BenchmarkMetricKey::Resus => 'monthly_reminder.insight.resus',
            BenchmarkMetricKey::Cpr => 'monthly_reminder.insight.cpr',
            BenchmarkMetricKey::WithPhysician => 'monthly_reminder.insight.physician',
            default => 'monthly_reminder.insight.benchmark',
        };

        return new HospitalInsight(
            $this->trans($key.'.title', [], $locale),
            $this->trans($key.'.body', [
                'period' => $reportingPeriodLabel,
                'primary_percent' => $this->shareFormatter->format($primaryValue, $this->locale($locale)),
                'baseline_percent' => $this->shareFormatter->format($comparisonValue, $this->locale($locale)),
                'delta_pp' => $this->formatSignedPercentagePoints($absoluteDelta, $locale),
                'baseline' => $baselinePeriodLabel,
            ], $locale),
            $absoluteDelta >= 0 ? HospitalInsightTrend::Up : HospitalInsightTrend::Down,
            $benchmarkingUrl,
            favourable: $this->isFavourable($metric->key, $absoluteDelta),
        );
    }

    /** The same rating as the tile of the figure, which follows the difference as shown with one decimal place. */
    private function isFavourable(BenchmarkMetricKey $key, float $absoluteDelta): ?bool
    {
        $higherIsFavourable = $key->higherIsFavourable();
        $shownDelta = round($absoluteDelta, 1);
        if (null === $higherIsFavourable || 0.0 === $shownDelta) {
            return null;
        }

        return ($shownDelta > 0.0) === $higherIsFavourable;
    }

    private function indicationInsight(
        BenchmarkDistribution $mix,
        string $benchmarkingUrl,
        string $baselinePeriodLabel,
        string $reportingPeriodLabel,
        ?string $locale,
    ): ?HospitalInsight {
        $top = null;
        $maxDeviation = 0.0;
        foreach ($mix->buckets as $bucket) {
            if (null === $bucket->primaryShare || null === $bucket->comparisonShare) {
                continue;
            }

            $deviation = abs($bucket->primaryShare - $bucket->comparisonShare);
            if ($deviation > $maxDeviation) {
                $maxDeviation = $deviation;
                $top = $bucket;
            }
        }

        if (!$top instanceof BenchmarkDistributionBucket || $maxDeviation < 1.0) {
            return null;
        }

        $primaryShare = $top->primaryShare ?? 0.0;
        $comparisonShare = $top->comparisonShare ?? 0.0;

        return new HospitalInsight(
            $this->trans('monthly_reminder.insight.indication.title', [], $locale),
            $this->trans('monthly_reminder.insight.indication.body', [
                'period' => $reportingPeriodLabel,
                'indication' => $top->label,
                'primary_percent' => $this->shareFormatter->format($primaryShare, $this->locale($locale)),
                'baseline_percent' => $this->shareFormatter->format($comparisonShare, $this->locale($locale)),
                'delta_pp' => $this->formatSignedPercentagePoints($primaryShare - $comparisonShare, $locale),
                'baseline' => $baselinePeriodLabel,
            ], $locale),
            $primaryShare >= $comparisonShare
                ? HospitalInsightTrend::Up
                : HospitalInsightTrend::Down,
            $benchmarkingUrl,
        );
    }

    /**
     * @param array<string, string|int|float> $parameters
     */
    private function trans(string $id, array $parameters = [], ?string $locale = null): string
    {
        if (null !== $locale) {
            return $this->translator->trans($id, $parameters, 'engagement', $locale);
        }

        return $this->translator->trans($id, $parameters, 'engagement');
    }

    private function formatSignedPercent(float $value, ?string $locale): string
    {
        return LocaleNumberFormat::percent($value, 1, $this->locale($locale), signed: true);
    }

    /**
     * Difference between two shares: percentage points, not a relative change.
     */
    private function formatSignedPercentagePoints(float $value, ?string $locale): string
    {
        return LocaleNumberFormat::decimal($value, 1, $this->locale($locale), signed: true)
            .' '.$this->trans('monthly_reminder.unit.percentage_points', [], $locale);
    }

    /** Numbers follow the language of the text (#1242). */
    private function locale(?string $locale): string
    {
        return $locale ?? $this->translator->getLocale();
    }
}
