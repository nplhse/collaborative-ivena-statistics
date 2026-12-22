<?php

declare(strict_types=1);

namespace App\Statistics\GenericAnalysis\Infrastructure\Query;

use App\Statistics\Application\Mapping\ClinicalIndicatorDefinitions;
use App\Statistics\GenericAnalysis\Domain\AllocationProjection;
use App\Statistics\GenericAnalysis\Domain\DTO\AnalysisDimension;
use App\Statistics\GenericAnalysis\Domain\DTO\AnalysisMeasure;

/**
 * The population of one allocation analysis: FROM clause, WHERE conditions with their parameters, and the
 * expressions of the axes. Every query of the analysis (result, cases per hospital, remainder, box plot) is built on
 * the same instance, so that they count the same allocations (#2845, #2913).
 */
final readonly class AllocationPopulationSql
{
    public const string PRIMARY_UNPIVOT_ALIAS = 'i';
    public const string SERIES_UNPIVOT_ALIAS = 'j';

    /**
     * @param string               $source          FROM clause without the indicator unpivot: one row per allocation
     * @param list<string>         $scopeConditions scope, period, excluded hospitals and filters
     * @param list<string>         $validConditions a valid value on every axis and, for a box plot, a valid measurement
     * @param array<string, mixed> $params
     * @param array<string, mixed> $types
     */
    public function __construct(
        public AnalysisDimension $primary,
        public ?AnalysisDimension $series,
        public bool $primaryIsUnpivot,
        public bool $seriesIsUnpivot,
        public string $source,
        public string $from,
        public array $scopeConditions,
        public array $validConditions,
        public array $params,
        public array $types,
        public ?AnalysisMeasure $measure = null,
    ) {
    }

    public function usesUnpivot(): bool
    {
        return $this->primaryIsUnpivot || $this->seriesIsUnpivot;
    }

    public function bucketExpression(): string
    {
        return $this->primaryIsUnpivot
            ? self::PRIMARY_UNPIVOT_ALIAS.'.indicator_key'
            : $this->primary->selectExpression();
    }

    public function seriesExpression(): ?string
    {
        if (!$this->series instanceof AnalysisDimension) {
            return null;
        }

        return match (true) {
            $this->primaryIsUnpivot && $this->seriesIsUnpivot => self::SERIES_UNPIVOT_ALIAS.'.indicator_key',
            $this->seriesIsUnpivot => self::PRIMARY_UNPIVOT_ALIAS.'.indicator_key',
            default => $this->series->selectExpression(),
        };
    }

    /**
     * @return list<string>
     */
    public function conditions(): array
    {
        return [...$this->scopeConditions, ...$this->validConditions];
    }

    public function where(): string
    {
        return implode(' AND ', $this->conditions());
    }

    /**
     * The condition under which an unpivoted row stands for an allocation that has the indicator of its bucket (and
     * of its series bucket, when both axes are indicator axes). Only meaningful when {@see self::usesUnpivot()}.
     */
    public function indicatorMatchCondition(): string
    {
        $primaryMatch = ClinicalIndicatorDefinitions::indicatorMatchCaseExpression(
            AllocationProjection::ALIAS,
            self::PRIMARY_UNPIVOT_ALIAS,
        );

        if ($this->primaryIsUnpivot && $this->seriesIsUnpivot) {
            return sprintf(
                '(%s) AND (%s)',
                $primaryMatch,
                ClinicalIndicatorDefinitions::indicatorMatchCaseExpression(
                    AllocationProjection::ALIAS,
                    self::SERIES_UNPIVOT_ALIAS,
                ),
            );
        }

        return $primaryMatch;
    }
}
