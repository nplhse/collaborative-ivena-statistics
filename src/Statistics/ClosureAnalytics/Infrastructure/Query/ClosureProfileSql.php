<?php

declare(strict_types=1);

namespace App\Statistics\ClosureAnalytics\Infrastructure\Query;

use App\Statistics\ClosureAnalytics\Application\Profile\ClosureProfileKind;
use App\Statistics\ClosureAnalytics\Application\Profile\ClosureProfileRef;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeStratum;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;

final class ClosureProfileSql
{
    /**
     * Full member set of one hospital, ignoring time bounds.
     * Requires :profile_hospital_id. facility_kind and closure_unit stay out of the token.
     */
    public static function signatureCtes(): string
    {
        return <<<'SQL'
profile_member_token AS (
    SELECT ai.event_id,
           ai.hospital_id,
           ai.speciality_id::text || ':' || ai.department_id::text || ':' || cl.care_level || ':' || ai.reason AS token
    FROM closure_analysis_interval ai
    INNER JOIN closure_analysis_care_level cl ON cl.analysis_interval_id = ai.id
    WHERE ai.hospital_id = :profile_hospital_id
),
profile_signature AS (
    SELECT event_id,
           hospital_id,
           md5(string_agg(DISTINCT token, ',' ORDER BY token)) AS profile_key
    FROM profile_member_token
    GROUP BY event_id, hospital_id
)
SQL;
    }

    public static function volumePredicate(ClosureProfileRef $profile, bool $andPrefix): string
    {
        $predicate = match ($profile->kind) {
            ClosureProfileKind::Speciality => 'h.speciality_id = :profile_speciality_id',
            ClosureProfileKind::Department => 'h.department_id = :profile_department_id',
            default => null,
        };
        if (null === $predicate) {
            return $andPrefix ? '' : 'TRUE';
        }

        return $andPrefix ? 'AND '.$predicate : $predicate;
    }

    /**
     * @param array<string, mixed> $params
     * @param array<string, mixed> $types
     */
    public static function stratumSql(ClosureVolumeStratum $stratum, array &$params, array &$types): string
    {
        $params['profile_metrics'] = $stratum->metricValues();
        $types['profile_metrics'] = ArrayParameterType::STRING;

        return "h.scope = 'speciality' AND h.metric_kind IN (:profile_metrics) AND h.closure_relevance <> 'none'";
    }

    /**
     * @param array<string, mixed> $params
     */
    public static function assignmentPeriod(array $params): string
    {
        $parts = [];
        if (isset($params['period_from'])) {
            $parts[] = 'a.created_at >= :period_from';
        }
        if (isset($params['period_to'])) {
            $parts[] = 'a.created_at < :period_to';
        }

        return [] === $parts ? 'TRUE' : implode(' AND ', $parts);
    }

    /**
     * @param array<string, mixed> $params
     * @param array<string, mixed> $types
     */
    public static function bindProfileAssignmentParams(ClosureProfileRef $profile, array &$params, array &$types): void
    {
        if (ClosureProfileKind::Department === $profile->kind) {
            $params['profile_department_id'] = (int) $profile->key;
            $types['profile_department_id'] = ParameterType::INTEGER;
        }
        if (ClosureProfileKind::Speciality === $profile->kind) {
            $params['profile_speciality_id'] = (int) $profile->key;
            $types['profile_speciality_id'] = ParameterType::INTEGER;
        }
    }
}
