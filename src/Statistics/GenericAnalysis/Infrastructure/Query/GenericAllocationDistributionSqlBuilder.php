<?php

declare(strict_types=1);

namespace App\Statistics\GenericAnalysis\Infrastructure\Query;

use App\Statistics\Application\Mapping\StatisticsTransportTimeSql;
use App\Statistics\GenericAnalysis\Domain\AllocationProjection;
use App\Statistics\GenericAnalysis\Domain\DTO\AnalysisMeasure;
use App\Statistics\GenericAnalysis\Domain\DTO\AnalysisQuery;

/**
 * Single transport times per bucket (and series) for box plots, on the population of
 * {@see AllocationPopulationSqlBuilder} with valid transport times only (#1787, #2862), or the valid values of a plugin
 * measure (ADR 059). With a clinical indicator
 * axis an allocation yields one value for every indicator it has, as it is counted once per indicator (#2913).
 *
 * @phpstan-type SqlBuildResult array{0: string, 1: array<string, mixed>, 2: array<string, mixed>}
 */
final readonly class GenericAllocationDistributionSqlBuilder
{
    public function __construct(
        private AllocationPopulationSqlBuilder $populationSqlBuilder,
    ) {
    }

    /**
     * @return SqlBuildResult
     */
    public function build(AnalysisQuery $query): array
    {
        // A plugin measure (ADR 059) replaces the transport time: its valid values, in minutes.
        $population = $this->populationSqlBuilder->build(null !== $query->measureKey ? $query : $query->withValidTransportTimeOnly());

        $selectParts = [sprintf('%s AS bucket', $population->bucketExpression())];
        $orderParts = ['bucket'];

        $seriesExpr = $population->seriesExpression();
        if (null !== $seriesExpr) {
            $selectParts[] = sprintf('%s AS series', $seriesExpr);
            $orderParts[] = 'series';
        }

        $selectParts[] = sprintf(
            '%s AS value',
            $population->measure instanceof AnalysisMeasure
                ? sprintf('CAST(%s AS double precision)', $population->measure->column)
                : StatisticsTransportTimeSql::preciseMinutesExpression(AllocationProjection::ALIAS),
        );

        $conditions = $population->conditions();
        if ($population->usesUnpivot()) {
            $conditions[] = sprintf('(%s)', $population->indicatorMatchCondition());
        }

        $sql = sprintf(
            "SELECT\n    %s\nFROM %s\nWHERE %s\nORDER BY %s",
            implode(",\n    ", $selectParts),
            $population->from,
            implode(' AND ', $conditions),
            implode(', ', $orderParts),
        );

        return [$sql, $population->params, $population->types];
    }
}
