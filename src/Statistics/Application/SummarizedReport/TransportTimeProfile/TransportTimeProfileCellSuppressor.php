<?php

declare(strict_types=1);

namespace App\Statistics\Application\SummarizedReport\TransportTimeProfile;

use App\Statistics\Application\CellSuppression\CellSuppressionContext;
use App\Statistics\Application\CellSuppression\CellSuppressionLabel;
use App\Statistics\Application\CellSuppression\CellSuppressionReason;
use App\Statistics\Application\Mapping\StatisticsTransportTimeBucketSql;
use App\Statistics\Application\SummarizedReport\TransportTimeProfile\Dto\TransportTimeProfileMatrixRow;
use App\Statistics\Application\SummarizedReport\TransportTimeProfile\Dto\TransportTimeProfileMatrixSection;

/**
 * Applies the small-cell rule (#1858) to the finished matrix of the transport time profile:
 *
 * - the case counts of the buckets add up to the known total, so they are one partition; a hidden bucket hides its
 *   whole column, because its rows would add up to the hidden count;
 * - gender, urgency and transport mode add up to the bucket, so each bucket's rows are a partition;
 * - physician, resuscitation room and cath lab, and the top 5 rankings, are single cells.
 */
final readonly class TransportTimeProfileCellSuppressor
{
    /** Composition sections => cell key dimension. */
    private const array PARTITIONS = [
        'gender' => 'gender',
        'urgency' => 'urgency',
        'transport_mode' => 'transport_type',
    ];

    /** Rate rows => cell key dimension. */
    private const array RATES = [
        'with_physician' => 'physician',
        'requires_resus' => 'resus',
        'requires_cathlab' => 'cathlab',
    ];

    /** Ranked sections => cell key dimension. */
    private const array RANKINGS = [
        'departments' => 'department',
        'specialities' => 'speciality',
        'indications' => 'indication',
    ];

    public function __construct(
        private CellSuppressionLabel $cellSuppressionLabel,
    ) {
    }

    /**
     * @param list<TransportTimeProfileMatrixSection> $sections
     *
     * @return array{list<TransportTimeProfileMatrixSection>, array<string, string>} sections, hidden bucket => text
     */
    public function apply(array $sections, CellSuppressionContext $cells): array
    {
        $volumeCases = [];
        foreach ($sections as $section) {
            if ('volume' === $section->key) {
                foreach ($section->rows as $row) {
                    if ('cases' === $row->key) {
                        foreach ($row->cells as $bucket => $cell) {
                            $volumeCases['volume.'.$bucket] = $cell->count ?? 0;
                        }
                    }
                }
            }
        }
        $hiddenBuckets = [];
        foreach ($cells->partition($volumeCases) as $key => $reason) {
            $hiddenBuckets[substr($key, \strlen('volume.'))] = $this->cellSuppressionLabel->label($reason);
        }

        $result = [];
        foreach ($sections as $section) {
            $hidden = $this->hiddenCells($section, $cells);
            $rows = [];
            foreach ($section->rows as $row) {
                $rowCells = [];
                foreach ($row->cells as $bucket => $cell) {
                    $bucket = (string) $bucket;
                    $label = $hiddenBuckets[$bucket] ?? $hidden[$row->key][$bucket] ?? null;
                    $rowCells[$bucket] = null !== $label && !$cell->isEmpty() ? $cell->suppressed($label) : $cell;
                }
                $rows[] = new TransportTimeProfileMatrixRow($row->key, $row->label, $row->kind, $rowCells, $row->overallPercent, $row->shortLabel);
            }
            $result[] = new TransportTimeProfileMatrixSection($section->key, $section->titleKey, $rows);
        }

        return [$result, $hiddenBuckets];
    }

    /**
     * Applies the hidden cells to the charts. A hidden value is null and carries the text of its cell, so the chart
     * leaves it out and names it in the tooltip. The other groups of the bucket keep their share: the table shows
     * them as well, and the partition rule already keeps the hidden ones from being calculated (#3186).
     *
     * @param array<string, array<string, mixed>>     $chartSpecs
     * @param list<TransportTimeProfileMatrixSection> $sections      result of {@see self::apply()}; the rows of gender and
     *                                                               urgency are in the order of the chart series
     * @param array<string, string>                   $hiddenBuckets
     *
     * @return array<string, array<string, mixed>>
     */
    public function applyToChartSpecs(array $chartSpecs, array $sections, array $hiddenBuckets): array
    {
        $buckets = StatisticsTransportTimeBucketSql::DISPLAY_BUCKET_KEYS;

        if (isset($chartSpecs['cases']) && [] !== $hiddenBuckets) {
            $counts = \is_array($chartSpecs['cases']['counts'] ?? null) ? $chartSpecs['cases']['counts'] : [];
            $labels = [];
            foreach ($buckets as $index => $bucket) {
                $labels[] = $hiddenBuckets[$bucket] ?? null;
                if (isset($hiddenBuckets[$bucket])) {
                    $counts[$index] = null;
                }
            }
            $chartSpecs['cases']['counts'] = $counts;
            $chartSpecs['cases']['suppressedLabels'] = $labels;
        }

        foreach ($sections as $section) {
            if (!\in_array($section->key, ['gender', 'urgency'], true) || !\is_array($chartSpecs[$section->key]['series'] ?? null)) {
                continue;
            }
            foreach ($section->rows as $seriesIndex => $row) {
                $entry = $chartSpecs[$section->key]['series'][$seriesIndex] ?? null;
                if (!\is_array($entry) || !\is_array($entry['data'] ?? null)) {
                    continue;
                }
                $labels = \is_array($entry['suppressedLabels'] ?? null) ? $entry['suppressedLabels'] : array_fill(0, \count($buckets), null);
                foreach ($buckets as $index => $bucket) {
                    $label = ($row->cells[$bucket] ?? null)?->suppressionLabel;
                    if (null !== $label) {
                        $entry['data'][$index] = null;
                        $labels[$index] = $label;
                    }
                }
                if ([] !== array_filter($labels)) {
                    $entry['suppressedLabels'] = $labels;
                }
                $chartSpecs[$section->key]['series'][$seriesIndex] = $entry;
            }
        }

        return $chartSpecs;
    }

    /**
     * @return array<string, array<string, string>> row key => bucket => text
     */
    private function hiddenCells(TransportTimeProfileMatrixSection $section, CellSuppressionContext $cells): array
    {
        $hidden = [];
        if (isset(self::PARTITIONS[$section->key])) {
            $dimension = self::PARTITIONS[$section->key];
            $byBucket = [];
            foreach ($section->rows as $row) {
                foreach ($row->cells as $bucket => $cell) {
                    $byBucket[(string) $bucket][$dimension.'.'.$bucket.'.'.$row->key] = $cell->count ?? 0;
                }
            }
            foreach ($byBucket as $bucket => $cases) {
                foreach ($cells->partition($cases) as $key => $reason) {
                    $hidden[substr($key, \strlen($dimension.'.'.$bucket.'.'))][$bucket] = $this->cellSuppressionLabel->label($reason);
                }
            }

            return $hidden;
        }

        foreach ($section->rows as $row) {
            foreach ($row->cells as $bucket => $cell) {
                $key = match (true) {
                    isset(self::RATES[$row->key]) => self::RATES[$row->key].'.'.$bucket.'.1',
                    isset(self::RANKINGS[$section->key]) && null !== $cell->entityId => self::RANKINGS[$section->key].'.'.$bucket.'.'.$cell->entityId,
                    default => null,
                };
                if (null === $key) {
                    continue;
                }
                $reason = $cells->reason($key, $cell->count ?? 0);
                if ($reason instanceof CellSuppressionReason) {
                    $hidden[$row->key][(string) $bucket] = $this->cellSuppressionLabel->label($reason);
                }
            }
        }

        return $hidden;
    }
}
