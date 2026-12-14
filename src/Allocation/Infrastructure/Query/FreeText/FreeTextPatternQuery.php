<?php

declare(strict_types=1);

namespace App\Allocation\Infrastructure\Query\FreeText;

use App\Allocation\Application\Contracts\FreeTextPatternReaderInterface;
use App\Allocation\Application\FreeText\FreeTextEvaluationScope;
use App\Allocation\Application\FreeText\FreeTextPatternCategory;
use Doctrine\DBAL\Connection;

/**
 * Number of filled notes that match each pattern (#1571), plus the notes with at least one personal-data indicator
 * (`any_personal_data`). A note counts once per pattern however often the pattern occurs in it. Returns counts only.
 *
 * @psalm-suppress UnusedClass Wired via FreeTextPatternReaderInterface autowiring.
 */
final readonly class FreeTextPatternQuery implements FreeTextPatternReaderInterface
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    #[\Override]
    public function fetch(FreeTextEvaluationScope $scope, array $patterns): array
    {
        if ([] === $patterns) {
            return [];
        }

        $sql = FreeTextScopeSql::for($scope);
        $params = $sql->params;
        $columns = [];
        $personal = [];
        foreach ($patterns as $index => $pattern) {
            $params['pattern'.$index] = $pattern->regex;
            $columns[] = \sprintf('COUNT(*) FILTER (WHERE a.notes ~* :pattern%d)::int AS p%d', $index, $index);
            if (FreeTextPatternCategory::PERSONAL_DATA === $pattern->category) {
                $personal[] = \sprintf('a.notes ~* :pattern%d', $index);
            }
        }
        $columns[] = [] === $personal
            ? '0 AS any_personal'
            : \sprintf('COUNT(*) FILTER (WHERE %s)::int AS any_personal', implode(' OR ', $personal));

        /** @var list<array<string, int|string>> $rows */
        $rows = $this->connection->fetchAllAssociative(
            \sprintf(
                <<<'SQL'
SELECT %s AS group_key,
       %s
FROM allocation a
%s
GROUP BY 1
ORDER BY 1
SQL,
                $sql->groupExpression,
                implode(",\n       ", $columns),
                $sql->where("a.notes !~ '^\\s*$'"),
            ),
            $params,
            $sql->types,
        );

        $result = [];
        foreach ($rows as $row) {
            $counts = [];
            foreach ($patterns as $index => $pattern) {
                $counts[$pattern->key] = (int) $row['p'.$index];
            }
            if ([] !== $personal) {
                $counts[self::ANY_PERSONAL_DATA] = (int) $row['any_personal'];
            }
            $result[(string) $row['group_key']] = $counts;
        }

        return $result;
    }
}
