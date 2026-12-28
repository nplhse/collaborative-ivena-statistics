<?php

declare(strict_types=1);

namespace App\Statistics\AnalysisExplorer\UI\Http;

use App\Allocation\Domain\Enum\AllocationUrgency;
use App\Statistics\AnalysisExplorer\Application\ExplorerAssistantFilters;
use App\Statistics\AnalysisExplorer\Application\ExplorerAssistantQuery;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDataSourceKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDimensionGrain;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDimensionKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisMetricKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\ExplorerAssistantGoal;
use App\Statistics\AnalysisExplorer\Domain\Enum\ExplorerQueryKeys;
use App\Statistics\Application\Mapping\AllocationStatsGenderProjectionCode;
use App\Statistics\Application\Mapping\AllocationStatsTransportTypeProjectionCode;
use App\Statistics\Application\Mapping\StatisticsAgeGroupFilter;
use App\Statistics\Application\StatisticsQueryValue;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\Request;

final class ExplorerAssistantQueryFactory
{
    public function fromRequest(Request $request): ExplorerAssistantQuery
    {
        $malformed = false;

        $goal = $this->optionalEnum(ExplorerAssistantGoal::class, $request, ExplorerQueryKeys::GUIDE, $malformed);
        $row = $this->optionalEnum(AnalysisDimensionKey::class, $request, ExplorerQueryKeys::ROW, $malformed);
        $column = $this->optionalEnum(AnalysisDimensionKey::class, $request, ExplorerQueryKeys::COLUMN, $malformed);
        $grain = $this->optionalEnum(AnalysisDimensionGrain::class, $request, ExplorerQueryKeys::GRAIN, $malformed);
        $columnGrain = $this->optionalEnum(AnalysisDimensionGrain::class, $request, ExplorerQueryKeys::COLUMN_GRAIN, $malformed);
        $metric = $this->optionalEnum(AnalysisMetricKey::class, $request, ExplorerQueryKeys::METRIC, $malformed)
            ?? AnalysisMetricKey::AllocationCount;
        $dataSource = $this->optionalEnum(AnalysisDataSourceKey::class, $request, ExplorerQueryKeys::DATA_SOURCE, $malformed)
            ?? AnalysisDataSourceKey::Allocations;

        return new ExplorerAssistantQuery(
            $goal instanceof ExplorerAssistantGoal ? $goal : null,
            $row instanceof AnalysisDimensionKey ? $row : null,
            $column instanceof AnalysisDimensionKey ? $column : null,
            $grain instanceof AnalysisDimensionGrain ? $grain : null,
            $columnGrain instanceof AnalysisDimensionGrain ? $columnGrain : null,
            $metric instanceof AnalysisMetricKey ? $metric : AnalysisMetricKey::AllocationCount,
            $dataSource instanceof AnalysisDataSourceKey ? $dataSource : AnalysisDataSourceKey::Allocations,
            $this->filtersFromQuery($request->query),
            $malformed,
        );
    }

    /**
     * @param class-string<\BackedEnum> $enumClass
     */
    private function optionalEnum(string $enumClass, Request $request, string $key, bool &$malformed): ?\BackedEnum
    {
        $raw = $request->query->all()[$key] ?? null;
        if (!\is_string($raw) || '' === trim($raw)) {
            return null;
        }

        $value = $enumClass::tryFrom(StatisticsQueryValue::parseText($raw));
        if (!$value instanceof \BackedEnum) {
            $malformed = true;

            return null;
        }

        return $value;
    }

    /**
     * An invalid filter sets no restriction, as in the filter drawer. Only the values that define the analysis make the
     * query malformed (#2699).
     *
     * @param InputBag<string> $query
     */
    private function filtersFromQuery(InputBag $query): ExplorerAssistantFilters
    {
        $ageGroup = StatisticsQueryValue::text($query, 'age_group');

        return new ExplorerAssistantFilters(
            departmentId: StatisticsQueryValue::positiveInt($query, 'department'),
            specialityId: StatisticsQueryValue::positiveInt($query, 'speciality'),
            urgency: AllocationUrgency::tryFromQueryValue(StatisticsQueryValue::positiveInt($query, 'urgency'))?->value,
            transportType: AllocationStatsTransportTypeProjectionCode::tryFrom(StatisticsQueryValue::positiveInt($query, 'transport_type') ?? 0)?->value,
            gender: AllocationStatsGenderProjectionCode::tryFrom(StatisticsQueryValue::positiveInt($query, 'gender') ?? 0)?->value,
            ageGroup: StatisticsAgeGroupFilter::isKnown($ageGroup) ? $ageGroup : null,
            resus: StatisticsQueryValue::optionalFlag(StatisticsQueryValue::text($query, 'resus')),
            cpr: StatisticsQueryValue::optionalFlag(StatisticsQueryValue::text($query, 'cpr')),
            ventilation: StatisticsQueryValue::optionalFlag(StatisticsQueryValue::text($query, 'ventilation')),
            assignmentId: StatisticsQueryValue::positiveInt($query, 'assignment'),
            indicationId: StatisticsQueryValue::positiveInt($query, 'indication'),
            secondaryIndicationId: StatisticsQueryValue::positiveInt($query, 'secondary_indication'),
            indicationGroupId: StatisticsQueryValue::positiveInt($query, 'indication_group'),
        );
    }
}
