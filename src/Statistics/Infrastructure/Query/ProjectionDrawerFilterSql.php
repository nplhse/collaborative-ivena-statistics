<?php

declare(strict_types=1);

namespace App\Statistics\Infrastructure\Query;

use App\Statistics\Application\DTO\StatisticsDrawerFilter;
use App\Statistics\Application\Mapping\DepartmentWasClosedSql;
use App\Statistics\Application\Mapping\StatisticsAgeGroupFilter;

/**
 * DBAL WHERE fragments for {@see StatisticsDrawerFilter} on allocation_stats_projection.
 */
final class ProjectionDrawerFilterSql
{
    /**
     * @return array{0: list<string>, 1: array<string, mixed>}
     */
    public function apply(StatisticsDrawerFilter $filter, string $columnPrefix = ''): array
    {
        $prefix = '' === $columnPrefix ? '' : rtrim($columnPrefix, '.').'.';
        $conditions = [];
        $params = [];

        if (null !== $filter->gender) {
            $conditions[] = sprintf('%sgender_code = :drawer_gender', $prefix);
            $params['drawer_gender'] = $filter->gender;
        }

        if (null !== $filter->urgency) {
            $conditions[] = sprintf('%surgency_code = :drawer_urgency', $prefix);
            $params['drawer_urgency'] = $filter->urgency;
        }

        if (null !== $filter->ageGroup) {
            $ageCondition = StatisticsAgeGroupFilter::sqlCondition($prefix.'age', $filter->ageGroup);
            if (null !== $ageCondition) {
                $conditions[] = $ageCondition;
            }
        }

        if (null !== $filter->department) {
            $conditions[] = sprintf('%sdepartment_id = :drawer_department_id', $prefix);
            $params['drawer_department_id'] = $filter->department;
        }

        if (null !== $filter->speciality) {
            $conditions[] = sprintf('%sspeciality_id = :drawer_speciality_id', $prefix);
            $params['drawer_speciality_id'] = $filter->speciality;
        }

        // Literals, not parameters: DBAL binds an untyped false as '', which PostgreSQL rejects as a boolean (#2822).
        foreach ([
            'requires_resus' => $filter->requiresResus,
            'requires_cathlab' => $filter->requiresCathlab,
            'is_ventilated' => $filter->isVentilated,
            'is_shock' => $filter->isShock,
            'is_cpr' => $filter->isCpr,
            'is_pregnant' => $filter->isPregnant,
            'is_work_accident' => $filter->isWorkAccident,
        ] as $column => $flag) {
            if (null !== $flag) {
                $conditions[] = sprintf('%s%s = %s', $prefix, $column, $flag ? 'TRUE' : 'FALSE');
            }
        }

        // A concrete infection wins over the infectious flag, as in StatisticsDrawerFilter::toQueryParams() (#2043).
        if (null !== $filter->isInfectious && null === $filter->infection) {
            $conditions[] = $filter->isInfectious
                ? sprintf('%sinfection_id IS NOT NULL', $prefix)
                : sprintf('%sinfection_id IS NULL', $prefix);
        }

        if (null !== $filter->infection) {
            $conditions[] = sprintf('%sinfection_id = :drawer_infection_id', $prefix);
            $params['drawer_infection_id'] = $filter->infection;
        }

        if (true === $filter->departmentWasClosed) {
            $conditions[] = DepartmentWasClosedSql::closed('' === $prefix ? null : rtrim($prefix, '.'));
        } elseif (false === $filter->departmentWasClosed) {
            $conditions[] = DepartmentWasClosedSql::regular('' === $prefix ? null : rtrim($prefix, '.'));
        }

        return [$conditions, $params];
    }
}
