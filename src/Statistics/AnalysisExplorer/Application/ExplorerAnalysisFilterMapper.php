<?php

declare(strict_types=1);

namespace App\Statistics\AnalysisExplorer\Application;

use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisAxisRef;
use App\Statistics\AnalysisExplorer\Domain\Exception\InvalidExplorerConfigException;
use App\Statistics\AnalysisExplorer\Domain\ExplorerAnalysisFilterCatalog;
use App\Statistics\AnalysisExplorer\UI\Form\Data\ExplorerEditFormData;
use App\Statistics\Application\Mapping\StatisticsAgeGroupFilter;
use App\Statistics\Application\StatisticsQueryValue;
use App\Statistics\GenericAnalysis\Domain\DTO\AnalysisFilter;
use App\Statistics\GenericAnalysis\Domain\Enum\AnalysisFilterOperator;

final readonly class ExplorerAnalysisFilterMapper
{
    /**
     * @return list<AnalysisFilter>
     */
    public function fromFormData(ExplorerEditFormData $formData): array
    {
        $filters = [];

        if (null !== $formData->filterDepartmentId) {
            $filters[] = new AnalysisFilter('department', AnalysisFilterOperator::Equals, $formData->filterDepartmentId);
        }

        if (null !== $formData->filterSpecialityId) {
            $filters[] = new AnalysisFilter('speciality', AnalysisFilterOperator::Equals, $formData->filterSpecialityId);
        }

        if (null !== $formData->filterUrgency) {
            $filters[] = new AnalysisFilter('urgency', AnalysisFilterOperator::Equals, $formData->filterUrgency);
        }

        if (null !== $formData->filterTransportType) {
            $filters[] = new AnalysisFilter('transport_type', AnalysisFilterOperator::Equals, $formData->filterTransportType);
        }

        if (null !== $formData->filterGender) {
            $filters[] = new AnalysisFilter('gender', AnalysisFilterOperator::Equals, $formData->filterGender);
        }

        if (null !== $formData->filterAgeGroup && '' !== $formData->filterAgeGroup) {
            $filters[] = new AnalysisFilter('age_group', AnalysisFilterOperator::Equals, $formData->filterAgeGroup);
        }

        if (null !== $formData->filterResus) {
            $filters[] = new AnalysisFilter('resus', AnalysisFilterOperator::Equals, $formData->filterResus ? 1 : 0);
        }

        if (null !== $formData->filterCpr) {
            $filters[] = new AnalysisFilter('cpr', AnalysisFilterOperator::Equals, $formData->filterCpr ? 1 : 0);
        }

        if (null !== $formData->filterVentilation) {
            $filters[] = new AnalysisFilter('ventilation', AnalysisFilterOperator::Equals, $formData->filterVentilation ? 1 : 0);
        }

        if (null !== $formData->filterAssignmentId) {
            $filters[] = new AnalysisFilter('assignment', AnalysisFilterOperator::Equals, $formData->filterAssignmentId);
        }

        if (null !== $formData->filterIndicationId) {
            $filters[] = new AnalysisFilter('indication', AnalysisFilterOperator::Equals, $formData->filterIndicationId);
        }

        if (null !== $formData->filterSecondaryIndicationId) {
            $filters[] = new AnalysisFilter('secondary_indication', AnalysisFilterOperator::Equals, $formData->filterSecondaryIndicationId);
        }

        if (null !== $formData->filterIndicationGroupId) {
            $filters[] = new AnalysisFilter('indication_group', AnalysisFilterOperator::Equals, $formData->filterIndicationGroupId);
        }

        foreach ($formData->pluginFilters as $dimensionKey => $bucket) {
            if (null !== $bucket) {
                $filters[] = new AnalysisFilter($dimensionKey, AnalysisFilterOperator::Equals, $bucket);
            }
        }

        return $this->sanitize($filters);
    }

    /**
     * @param list<AnalysisFilter> $filters
     */
    public function applyToFormData(ExplorerEditFormData $formData, array $filters): ExplorerEditFormData
    {
        $formData->filterDepartmentId = null;
        $formData->filterSpecialityId = null;
        $formData->filterUrgency = null;
        $formData->filterTransportType = null;
        $formData->filterGender = null;
        $formData->filterAgeGroup = null;
        $formData->filterResus = null;
        $formData->filterCpr = null;
        $formData->filterVentilation = null;
        $formData->filterAssignmentId = null;
        $formData->filterIndicationId = null;
        $formData->filterSecondaryIndicationId = null;
        $formData->filterIndicationGroupId = null;
        $formData->pluginFilters = [];

        foreach ($this->sanitize($filters) as $filter) {
            if (AnalysisAxisRef::isPluginKey($filter->dimensionKey)) {
                $formData->pluginFilters[$filter->dimensionKey] = $this->stringValue($filter->value);

                continue;
            }

            match ($filter->dimensionKey) {
                'department' => $formData->filterDepartmentId = $this->singleEntityId($filter->value),
                'speciality' => $formData->filterSpecialityId = $this->singleEntityId($filter->value),
                'urgency' => $formData->filterUrgency = $this->intValue($filter->value),
                'transport_type' => $formData->filterTransportType = $this->intValue($filter->value),
                'gender' => $formData->filterGender = $this->intValue($filter->value),
                'age_group' => $formData->filterAgeGroup = $this->stringValue($filter->value),
                'resus' => $formData->filterResus = 1 === $this->intValue($filter->value),
                'cpr' => $formData->filterCpr = 1 === $this->intValue($filter->value),
                'ventilation' => $formData->filterVentilation = 1 === $this->intValue($filter->value),
                'assignment' => $formData->filterAssignmentId = $this->intValue($filter->value),
                'indication' => $formData->filterIndicationId = $this->singleEntityId($filter->value),
                'secondary_indication' => $formData->filterSecondaryIndicationId = $this->singleEntityId($filter->value),
                'indication_group' => $formData->filterIndicationGroupId = $this->intValue($filter->value),
                default => null,
            };
        }

        return $formData;
    }

    /**
     * @param list<AnalysisFilter> $filters
     *
     * @return list<array{dimensionKey: string, operator: string, value: mixed}>
     */
    public function toStateArray(array $filters): array
    {
        return array_map(
            static fn (AnalysisFilter $filter): array => [
                'dimensionKey' => $filter->dimensionKey,
                'operator' => $filter->operator->value,
                'value' => $filter->value,
            ],
            $this->sanitize($filters),
        );
    }

    /**
     * @param list<mixed> $state
     *
     * @return list<AnalysisFilter>
     */
    public function fromStateArray(array $state): array
    {
        $filters = [];
        foreach ($state as $row) {
            if (!\is_array($row)) {
                continue;
            }

            $dimensionKey = (string) ($row['dimensionKey'] ?? '');
            if (!ExplorerAnalysisFilterCatalog::isAllowed($dimensionKey)) {
                throw new InvalidExplorerConfigException('stats.analysis_explorer.validation.invalid', ['filter' => $dimensionKey]);
            }

            $operatorValue = (string) ($row['operator'] ?? '');
            $operator = '' === $operatorValue
                ? AnalysisFilterOperator::Equals
                : AnalysisFilterOperator::tryFrom($operatorValue);
            if (!$operator instanceof AnalysisFilterOperator) {
                throw new InvalidExplorerConfigException('stats.analysis_explorer.validation.invalid', ['operator' => $operatorValue]);
            }

            $filters[] = new AnalysisFilter(
                dimensionKey: $dimensionKey,
                operator: $operator,
                value: $row['value'] ?? '',
            );
        }

        return $this->sanitize($filters);
    }

    /**
     * @param list<AnalysisFilter> $filters
     *
     * @return list<AnalysisFilter>
     */
    private function sanitize(array $filters): array
    {
        return array_values(array_filter(
            $filters,
            static fn (AnalysisFilter $filter): bool => ExplorerAnalysisFilterCatalog::isAllowed($filter->dimensionKey)
                && ('age_group' !== $filter->dimensionKey
                    || (\is_string($filter->value) && StatisticsAgeGroupFilter::isKnown($filter->value))),
        ));
    }

    /**
     * @param int|string|bool|list<int|string|bool> $value
     */
    private function singleEntityId(int|string|bool|array $value): ?int
    {
        if (\is_array($value)) {
            foreach ($value as $item) {
                $int = $this->intValue($item);
                if (null !== $int) {
                    return $int;
                }
            }

            return null;
        }

        return $this->intValue($value);
    }

    /**
     * @param int|string|bool|array<mixed> $value
     */
    private function intValue(int|string|bool|array $value): ?int
    {
        if (\is_array($value)) {
            return null;
        }

        if (\is_bool($value)) {
            return $value ? 1 : 0;
        }

        if (\is_int($value)) {
            return $value;
        }

        return '0' === $value ? 0 : StatisticsQueryValue::parsePositiveInt($value);
    }

    /**
     * @param int|string|bool|array<mixed> $value
     */
    private function stringValue(int|string|bool|array $value): ?string
    {
        if (!\is_string($value) || '' === $value) {
            return null;
        }

        return $value;
    }
}
