<?php

declare(strict_types=1);

namespace App\Statistics\Application\SummarizedReport\TransportTimeProfile;

use App\Statistics\Application\CellSuppression\CellSuppressionContext;
use App\Statistics\Application\CellSuppression\CellSuppressionLabel;
use App\Statistics\Application\CellSuppression\CellSuppressionReason;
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
