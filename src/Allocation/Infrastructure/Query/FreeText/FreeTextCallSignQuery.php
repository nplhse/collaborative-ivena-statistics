<?php

declare(strict_types=1);

namespace App\Allocation\Infrastructure\Query\FreeText;

use App\Allocation\Application\Contracts\FreeTextCallSignReaderInterface;
use App\Allocation\Application\FreeText\FreeTextEvaluationScope;
use App\Allocation\Application\FreeText\FreeTextPatternCatalog;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * EMS radio call signs in `allocation.notes` (#1571, decision D9). Every occurrence of
 * {@see FreeTextPatternCatalog::CALL_SIGN_REGEX} in a note counts; the matched text never leaves the database, only
 * its prefix key, separator variant and the number of its middle group.
 *
 * @psalm-suppress UnusedClass Wired via FreeTextCallSignReaderInterface autowiring.
 */
final readonly class FreeTextCallSignQuery implements FreeTextCallSignReaderInterface
{
    /**
     * Occurrences of the scope with their normalised parts. `date_like` marks a candidate that could be a date with
     * slashes or dashes (`12/03/80`): first group 1–31, middle group 1–12, last group two digits.
     */
    private const string OCCURRENCES = <<<'SQL'
SELECT a.id AS allocation_id,
       %s AS group_key,
       a.transport_type,
       a.is_with_physician,
       CASE
           WHEN m[1] IS NULL THEN 'none'
           WHEN lower(m[1]) LIKE 'florian%%' THEN 'florian'
           WHEN lower(m[1]) = 'christoph' THEN 'rth'
           ELSE lower(m[1])
       END AS prefix,
       CASE
           WHEN m[3] ~ '-' AND m[5] ~ '-' THEN 'dash'
           WHEN m[3] ~ '/' AND m[5] ~ '/' THEN 'slash'
           WHEN m[3] !~ '[-/]' AND m[5] !~ '[-/]' THEN 'space'
           ELSE 'mixed'
       END AS separator,
       m[4]::int AS middle_group,
       (m[2]::int BETWEEN 1 AND 31 AND m[4]::int BETWEEN 1 AND 12 AND char_length(m[6]) = 2) AS date_like
FROM allocation a
CROSS JOIN LATERAL regexp_matches(a.notes, :callSign, 'gi') AS m
%s
SQL;

    public function __construct(
        private Connection $connection,
    ) {
    }

    #[\Override]
    public function summary(FreeTextEvaluationScope $scope): array
    {
        $separators = [];
        foreach (FreeTextPatternCatalog::CALL_SIGN_SEPARATORS as $separator) {
            $separators[] = \sprintf("COUNT(*) FILTER (WHERE o.separator = '%s')::int AS separator_%s", $separator, $separator);
        }
        $prefixes = [];
        foreach (FreeTextPatternCatalog::CALL_SIGN_PREFIXES as $prefix) {
            $prefixes[] = \sprintf("COUNT(*) FILTER (WHERE o.prefix = '%s')::int AS prefix_%s", $prefix, $prefix);
        }

        [$occurrences, $params, $types] = $this->occurrences($scope);
        /** @var list<array<string, int|string>> $rows */
        $rows = $this->connection->fetchAllAssociative(
            \sprintf(
                <<<'SQL'
WITH o AS (%s),
per_row AS (
    SELECT o.group_key, o.allocation_id, COUNT(*) AS n
    FROM o
    GROUP BY o.group_key, o.allocation_id
),
rows_by_group AS (
    SELECT group_key, COUNT(*)::int AS rows_with, COUNT(*) FILTER (WHERE n > 1)::int AS rows_with_several
    FROM per_row
    GROUP BY group_key
)
SELECT o.group_key,
       r.rows_with,
       r.rows_with_several,
       COUNT(*)::int AS occurrences,
       COUNT(*) FILTER (WHERE o.date_like)::int AS date_like,
       %s,
       %s
FROM o
JOIN rows_by_group r ON r.group_key = o.group_key
GROUP BY o.group_key, r.rows_with, r.rows_with_several
ORDER BY o.group_key
SQL,
                $occurrences,
                implode(",\n       ", $separators),
                implode(",\n       ", $prefixes),
            ),
            $params,
            $types,
        );

        $result = [];
        foreach ($rows as $row) {
            $bySeparator = [];
            foreach (FreeTextPatternCatalog::CALL_SIGN_SEPARATORS as $separator) {
                $bySeparator[$separator] = (int) $row['separator_'.$separator];
            }
            $byPrefix = [];
            foreach (FreeTextPatternCatalog::CALL_SIGN_PREFIXES as $prefix) {
                $byPrefix[$prefix] = (int) $row['prefix_'.$prefix];
            }
            $result[(string) $row['group_key']] = [
                'rows' => (int) $row['rows_with'],
                'rows_with_several' => (int) $row['rows_with_several'],
                'occurrences' => (int) $row['occurrences'],
                'date_like' => (int) $row['date_like'],
                'separators' => $bySeparator,
                'prefixes' => $byPrefix,
            ];
        }

        return $result;
    }

    /**
     * Split by prefix, by transport type (`G`, `A`, `unknown`) and by physician accompaniment (`yes`, `no`,
     * `unknown`). Date-like candidates are left out, because their middle group is a month.
     */
    #[\Override]
    public function middleGroups(FreeTextEvaluationScope $scope): array
    {
        [$occurrences, $params, $types] = $this->occurrences($scope, "'".FreeTextScopeSql::TOTAL."'");

        /** @var list<array{middle_group: int|string, prefix: string, transport_type: string, physician: string, n: int|string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            \sprintf(
                <<<'SQL'
WITH o AS (%s)
SELECT o.middle_group,
       o.prefix,
       COALESCE(o.transport_type, 'unknown') AS transport_type,
       CASE WHEN o.is_with_physician IS NULL THEN 'unknown' WHEN o.is_with_physician THEN 'yes' ELSE 'no' END AS physician,
       COUNT(*)::int AS n
FROM o
WHERE NOT o.date_like
GROUP BY 1, 2, 3, 4
ORDER BY 1, 2, 3, 4
SQL,
                $occurrences,
            ),
            $params,
            $types,
        );

        $result = [];
        foreach ($rows as $row) {
            $middle = (int) $row['middle_group'];
            $count = (int) $row['n'];
            $entry = $result[$middle] ?? [
                'total' => 0,
                'prefixes' => array_fill_keys(FreeTextPatternCatalog::CALL_SIGN_PREFIXES, 0),
                'transport_types' => ['G' => 0, 'A' => 0, 'unknown' => 0],
                'physician' => ['yes' => 0, 'no' => 0, 'unknown' => 0],
            ];
            $entry['total'] += $count;
            $entry['prefixes'][$row['prefix']] = ($entry['prefixes'][$row['prefix']] ?? 0) + $count;
            $entry['transport_types'][$row['transport_type']] = ($entry['transport_types'][$row['transport_type']] ?? 0) + $count;
            $entry['physician'][$row['physician']] += $count;
            $result[$middle] = $entry;
        }

        return $result;
    }

    /**
     * @return array{string, array<string, mixed>, array<string, ArrayParameterType>}
     */
    private function occurrences(FreeTextEvaluationScope $scope, ?string $groupExpression = null): array
    {
        $sql = FreeTextScopeSql::for($scope);

        return [
            \sprintf(self::OCCURRENCES, $groupExpression ?? $sql->groupExpression, $sql->where()),
            [...$sql->params, 'callSign' => FreeTextPatternCatalog::CALL_SIGN_REGEX],
            $sql->types,
        ];
    }
}
