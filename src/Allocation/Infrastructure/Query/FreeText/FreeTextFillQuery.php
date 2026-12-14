<?php

declare(strict_types=1);

namespace App\Allocation\Infrastructure\Query\FreeText;

use App\Allocation\Application\Contracts\FreeTextFillReaderInterface;
use App\Allocation\Application\FreeText\FreeTextEvaluationScope;
use App\Allocation\Application\FreeText\FreeTextPatternCatalog;
use Doctrine\DBAL\Connection;

/**
 * Fill rate and length distribution of `allocation.notes` (#1571). Returns counts only.
 *
 * A note is blank when it is an empty string or holds only whitespace, filled otherwise. Lengths are counted in
 * characters of the stored value of filled notes, in the buckets of {@see FreeTextPatternCatalog::LENGTH_BUCKETS}.
 *
 * @psalm-suppress UnusedClass Wired via FreeTextFillReaderInterface autowiring.
 */
final readonly class FreeTextFillQuery implements FreeTextFillReaderInterface
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    #[\Override]
    public function fetch(FreeTextEvaluationScope $scope): array
    {
        $sql = FreeTextScopeSql::for($scope);
        $buckets = [];
        foreach (FreeTextPatternCatalog::LENGTH_BUCKETS as $index => [, $min, $max]) {
            $buckets[] = \sprintf(
                "COUNT(*) FILTER (WHERE a.notes !~ '^\\s*$' AND char_length(a.notes) BETWEEN %d AND %d)::int AS length_%d",
                $min,
                $max,
                $index,
            );
        }

        /** @var list<array<string, int|string>> $rows */
        $rows = $this->connection->fetchAllAssociative(
            \sprintf(
                <<<'SQL'
SELECT %s AS group_key,
       COUNT(*)::int AS rows_total,
       COUNT(*) FILTER (WHERE a.notes IS NULL)::int AS rows_null,
       COUNT(*) FILTER (WHERE a.notes ~ '^\s*$')::int AS rows_blank,
       COUNT(*) FILTER (WHERE a.notes !~ '^\s*$')::int AS rows_filled,
       %s
FROM allocation a
%s
GROUP BY 1
ORDER BY 1
SQL,
                $sql->groupExpression,
                implode(",\n       ", $buckets),
                $sql->where(),
            ),
            $sql->params,
            $sql->types,
        );

        $result = [];
        foreach ($rows as $row) {
            $lengths = [];
            foreach (FreeTextPatternCatalog::LENGTH_BUCKETS as $index => [$label]) {
                $lengths[$label] = (int) $row['length_'.$index];
            }
            $result[(string) $row['group_key']] = [
                'rows' => (int) $row['rows_total'],
                'null' => (int) $row['rows_null'],
                'blank' => (int) $row['rows_blank'],
                'filled' => (int) $row['rows_filled'],
                'lengths' => $lengths,
            ];
        }

        return $result;
    }
}
