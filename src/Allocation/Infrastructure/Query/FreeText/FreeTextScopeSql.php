<?php

declare(strict_types=1);

namespace App\Allocation\Infrastructure\Query\FreeText;

use App\Allocation\Application\FreeText\FreeTextEvaluationScope;
use App\Allocation\Application\FreeText\FreeTextGrouping;
use Doctrine\DBAL\ArrayParameterType;

/**
 * SQL fragments shared by the free-text evaluation queries (#1571): the group key and the scope filter on the
 * allocation alias `a`.
 */
final readonly class FreeTextScopeSql
{
    /** Group key of a row without hospital or IVENA time. */
    public const string UNKNOWN = 'unknown';

    /** Group key of the whole scope. */
    public const string TOTAL = 'total';

    /**
     * @param list<string>                      $conditions
     * @param array<string, mixed>              $params
     * @param array<string, ArrayParameterType> $types
     */
    private function __construct(
        public string $groupExpression,
        public array $conditions,
        public array $params,
        public array $types,
    ) {
    }

    public static function for(FreeTextEvaluationScope $scope): self
    {
        $group = match ($scope->grouping) {
            FreeTextGrouping::TOTAL => "'".self::TOTAL."'",
            FreeTextGrouping::HOSPITAL => "COALESCE(a.hospital_id::text, '".self::UNKNOWN."')",
            FreeTextGrouping::MONTH => "COALESCE(to_char(a.created_at, 'YYYY-MM'), '".self::UNKNOWN."')",
        };

        $conditions = [];
        $params = [];
        $types = [];
        if ([] !== $scope->hospitalIds) {
            $conditions[] = 'a.hospital_id IN (:hospitalIds)';
            $params['hospitalIds'] = $scope->hospitalIds;
            $types['hospitalIds'] = ArrayParameterType::INTEGER;
        }
        if ($scope->from instanceof \DateTimeImmutable) {
            $conditions[] = 'a.created_at >= :fromAt';
            $params['fromAt'] = $scope->from->format('Y-m-d H:i:s');
        }
        if ($scope->until instanceof \DateTimeImmutable) {
            $conditions[] = 'a.created_at < :untilAt';
            $params['untilAt'] = $scope->until->format('Y-m-d H:i:s');
        }

        return new self($group, $conditions, $params, $types);
    }

    /**
     * `WHERE …` of the scope plus the given conditions, or an empty string.
     */
    public function where(string ...$extra): string
    {
        $all = [...$this->conditions, ...$extra];

        return [] === $all ? '' : 'WHERE '.implode(' AND ', $all);
    }
}
