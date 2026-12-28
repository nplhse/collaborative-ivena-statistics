<?php

declare(strict_types=1);

namespace App\Statistics\GenericAnalysis\Infrastructure\Query;

use App\Statistics\Application\Mapping\ClinicalIndicatorDefinitions;
use App\Statistics\Application\Mapping\StatisticsAgeGroupFilter;
use App\Statistics\Application\Mapping\StatisticsTransportTimeSql;
use App\Statistics\GenericAnalysis\Domain\AllocationProjection;
use App\Statistics\GenericAnalysis\Domain\DTO\AnalysisDimension;
use App\Statistics\GenericAnalysis\Domain\DTO\AnalysisFilter;
use App\Statistics\GenericAnalysis\Domain\DTO\AnalysisMeasure;
use App\Statistics\GenericAnalysis\Domain\DTO\AnalysisQuery;
use App\Statistics\GenericAnalysis\Domain\DTO\FactSourceJoin;
use App\Statistics\GenericAnalysis\Domain\Enum\AnalysisFilterOperator;
use App\Statistics\GenericAnalysis\Domain\Exception\UnknownAnalysisDimensionException;
use App\Statistics\GenericAnalysis\Registry\DimensionRegistry;
use App\Statistics\GenericAnalysis\Registry\MeasureRegistry;
use Doctrine\DBAL\ArrayParameterType;

/**
 * Builds the population shared by all allocation analysis queries: the projection under its alias, the joins of
 * plugin fact sources, the indicator unpivot, scope and period, reference parameters, excluded hospitals, the valid-transport-time condition, the axes'
 * null conditions and the filters.
 */
final readonly class AllocationPopulationSqlBuilder
{
    private const string ENCOUNTER_ALIAS = 'enc';

    public function __construct(
        private DimensionRegistry $dimensionRegistry,
        private GenericAnalysisScopeSqlFilter $scopeSqlFilter,
        private MeasureRegistry $measureRegistry,
    ) {
    }

    public function build(AnalysisQuery $query): AllocationPopulationSql
    {
        $primary = $this->dimensionRegistry->get($query->primaryDimensionKey);
        $series = null !== $query->seriesDimensionKey
            ? $this->dimensionRegistry->get($query->seriesDimensionKey)
            : null;
        $primaryIsUnpivot = ClinicalIndicatorDefinitions::isUnpivotDimension($primary->key);
        $seriesIsUnpivot = $series instanceof AnalysisDimension
            && ClinicalIndicatorDefinitions::isUnpivotDimension($series->key);

        [$conditions, $params] = $this->scopeSqlFilter->applyScopeAndPeriod(
            $query->scopeCriteria,
            $query->periodBounds,
            AllocationProjection::ALIAS,
        );
        $types = $this->scopeSqlFilter->parameterTypes($params);
        ReferenceGroupSqlParameters::apply($query, $primary, $series, $params, $types);

        if ([] !== $query->excludedHospitalIds) {
            $conditions[] = AllocationProjection::column('hospital_id').' NOT IN (:excluded_hospital_ids)';
            $params['excluded_hospital_ids'] = $query->excludedHospitalIds;
            $types['excluded_hospital_ids'] = ArrayParameterType::INTEGER;
        }

        $validConditions = [];
        if ($query->validTransportTimeOnly) {
            $validConditions[] = StatisticsTransportTimeSql::validCondition(AllocationProjection::ALIAS);
        }

        $measure = null !== $query->measureKey ? $this->measureRegistry->get($query->measureKey) : null;
        if ($measure instanceof AnalysisMeasure) {
            $validConditions[] = $measure->validCondition();
        }

        if (!$query->includeNullBuckets) {
            $this->appendExcludeNullConditions($validConditions, $params, $types, $primary);
            if ($series instanceof AnalysisDimension) {
                $this->appendExcludeNullConditions($validConditions, $params, $types, $series);
            }
        }

        $joined = [$primary->factSource, $series?->factSource, $measure?->factSource];
        foreach ($query->filters as $filter) {
            if ($this->dimensionRegistry->has($filter->dimensionKey)) {
                $joined[] = $this->dimensionRegistry->get($filter->dimensionKey)->factSource;
            }
            [$filterSql, $filterParams, $filterTypes] = $this->buildFilter($filter);
            $conditions[] = $filterSql;
            $params = array_merge($params, $filterParams);
            $types = array_merge($types, $filterTypes);
        }

        $source = $this->buildSource($joined);

        return new AllocationPopulationSql(
            primary: $primary,
            series: $series,
            primaryIsUnpivot: $primaryIsUnpivot,
            seriesIsUnpivot: $seriesIsUnpivot,
            source: $source,
            from: $this->withUnpivot($source, $primary, $series, $primaryIsUnpivot, $seriesIsUnpivot),
            scopeConditions: $conditions,
            validConditions: $validConditions,
            params: $params,
            types: $types,
            measure: $measure,
        );
    }

    /**
     * @param list<FactSourceJoin|null> $joined the fact sources of the axes, the filters and the measure
     */
    private function buildSource(array $joined): string
    {
        return implode("\n", [
            sprintf('%s %s', AllocationProjection::TABLE, AllocationProjection::ALIAS),
            ...$this->factSourceJoins($joined),
        ]);
    }

    private function withUnpivot(
        string $source,
        AnalysisDimension $primary,
        ?AnalysisDimension $series,
        bool $primaryIsUnpivot,
        bool $seriesIsUnpivot,
    ): string {
        $parts = [$source];

        if ($primaryIsUnpivot) {
            $parts[] = 'CROSS JOIN '.ClinicalIndicatorDefinitions::crossJoinValuesSql(
                $primary->key,
                AllocationPopulationSql::PRIMARY_UNPIVOT_ALIAS,
            );
        }

        if ($seriesIsUnpivot && $series instanceof AnalysisDimension) {
            $parts[] = 'CROSS JOIN '.ClinicalIndicatorDefinitions::crossJoinValuesSql(
                $series->key,
                $primaryIsUnpivot ? AllocationPopulationSql::SERIES_UNPIVOT_ALIAS : AllocationPopulationSql::PRIMARY_UNPIVOT_ALIAS,
            );
        }

        return implode("\n", $parts);
    }

    /**
     * The joins of the plugin fact sources that the axes, filters and the measure read (ADR 059): one join of the allocation's
     * assigned encounter of the same hospital, and one left join per fact source, so allocations without an encounter
     * or without a fact row stay in the population.
     *
     * @param list<FactSourceJoin|null> $factSources
     *
     * @return list<string>
     */
    private function factSourceJoins(array $factSources): array
    {
        $joins = [];
        foreach ($factSources as $join) {
            if ($join instanceof FactSourceJoin) {
                $joins[$join->alias] = sprintf('LEFT JOIN %s %s ON %s.encounter_id = %s.id', $join->table, $join->alias, $join->alias, self::ENCOUNTER_ALIAS);
            }
        }
        if ([] === $joins) {
            return [];
        }
        ksort($joins);

        return [
            sprintf(
                'LEFT JOIN encounter %s ON %s.allocation_id = %s AND %s.hospital_id = %s',
                self::ENCOUNTER_ALIAS,
                self::ENCOUNTER_ALIAS,
                AllocationProjection::column('id'),
                self::ENCOUNTER_ALIAS,
                AllocationProjection::column('hospital_id'),
            ),
            ...array_values($joins),
        ];
    }

    /**
     * @param list<string>         $conditions
     * @param array<string, mixed> $params
     * @param array<string, mixed> $types
     */
    private function appendExcludeNullConditions(
        array &$conditions,
        array &$params,
        array &$types,
        AnalysisDimension $dimension,
    ): void {
        if (ClinicalIndicatorDefinitions::isUnpivotDimension($dimension->key)) {
            return;
        }

        $expr = $dimension->selectExpression();
        $conditions[] = sprintf('%s IS NOT NULL', $expr);

        if (null !== $dimension->requiresNonNullSourceColumn) {
            $conditions[] = sprintf('%s IS NOT NULL', $dimension->requiresNonNullSourceColumn);
        }

        if ([] !== $dimension->nullBucketKeys) {
            $param = 'exclude_null_bucket_'.$dimension->key;
            $conditions[] = sprintf('%s NOT IN (:%s)', $expr, $param);
            $params[$param] = $dimension->nullBucketKeys;
            $types[$param] = ArrayParameterType::STRING;
        }
    }

    /**
     * @return array{0: string, 1: array<string, mixed>, 2: array<string, mixed>}
     */
    private function buildFilter(AnalysisFilter $filter): array
    {
        if (!$this->dimensionRegistry->has($filter->dimensionKey)) {
            throw UnknownAnalysisDimensionException::forKey($filter->dimensionKey);
        }

        if ('age_group' === $filter->dimensionKey && \is_string($filter->value)) {
            if (!StatisticsAgeGroupFilter::isKnown($filter->value)) {
                // An unknown age group sets no restriction, as in the filter drawer (#1724).
                return ['TRUE', [], []];
            }

            $aggregateCondition = StatisticsAgeGroupFilter::sqlCondition(AllocationProjection::column('age'), $filter->value);
            if (null !== $aggregateCondition) {
                return [$aggregateCondition, [], []];
            }
        }

        $dimension = $this->dimensionRegistry->get($filter->dimensionKey);
        $expr = $dimension->selectExpression();
        $paramBase = 'filter_'.(preg_replace('/[^a-z0-9_]/', '_', $dimension->key) ?? $dimension->key);

        return match ($filter->operator) {
            AnalysisFilterOperator::Equals => [
                sprintf('%s = :%s', $expr, $paramBase),
                [$paramBase => $filter->value],
                [],
            ],
            AnalysisFilterOperator::In => $this->inFilter($expr, $paramBase, \is_array($filter->value) ? $filter->value : [$filter->value]),
        };
    }

    /**
     * @param list<int|string|bool> $values
     *
     * @return array{0: string, 1: array<string, mixed>, 2: array<string, mixed>}
     */
    private function inFilter(string $expr, string $paramBase, array $values): array
    {
        // Integer codes bind as integers, bucket keys such as plugin values as strings.
        $allIntegers = [] !== $values && array_all($values, static fn (int|string|bool $value): bool => \is_int($value));

        return [
            sprintf('%s IN (:%s)', $expr, $paramBase),
            [$paramBase => $values],
            [$paramBase => $allIntegers ? ArrayParameterType::INTEGER : ArrayParameterType::STRING],
        ];
    }
}
