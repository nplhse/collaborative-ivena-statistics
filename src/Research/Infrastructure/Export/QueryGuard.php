<?php

declare(strict_types=1);

namespace App\Research\Infrastructure\Export;

use App\Research\Application\Export\PlanInspector;
use App\Research\Application\Export\QueryCheckerInterface;
use App\Research\Application\Export\QueryViolation;
use App\Research\Domain\Enum\QueryKind;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\DBAL\Exception\DriverException;

/**
 * Checks an export query before it can be released (ADR 045): the text first, then EXPLAIN (VERBOSE, FORMAT JSON) and
 * the result column names on the export connection, in a read-only transaction. The query itself is not run.
 *
 * @psalm-suppress UnusedClass Autowired through its interface.
 */
final readonly class QueryGuard implements QueryCheckerInterface
{
    private const int TIMEOUT_SECONDS = 10;

    private const string INSUFFICIENT_PRIVILEGE = '42501';

    public function __construct(
        private ExportConnection $exportConnection,
    ) {
    }

    /**
     * @return list<QueryViolation> empty when the query passes
     */
    #[\Override]
    public function check(string $sql, QueryKind $kind): array
    {
        $violations = PlanInspector::inspectText($sql);
        if ([] !== $violations) {
            return $violations;
        }

        $connection = $this->exportConnection->get();
        if (!$connection instanceof Connection) {
            return [new QueryViolation(QueryViolation::CONNECTION_MISSING)];
        }

        $sql = PlanInspector::normalize($sql);
        try {
            $refusal = $this->exportConnection->refusal($connection);
            if (null !== $refusal) {
                return [new QueryViolation($refusal)];
            }

            return ExportConnection::readOnly($connection, self::TIMEOUT_SECONDS, static function (Connection $connection) use ($sql, $kind): array {
                /**
                 * @psalm-suppress TaintedInput SQL an administrator wrote for a data request (ADR 045), run with the
                 *                 export role (ADR 049), read-only and with a timeout. Here it is checked before it is saved.
                 */
                $explained = $connection->fetchOne('EXPLAIN (VERBOSE, FORMAT JSON) '.$sql);
                $decoded = json_decode(\is_string($explained) ? $explained : 'null', true);
                $plan = \is_array($decoded) && \is_array($decoded[0]['Plan'] ?? null) ? $decoded[0]['Plan'] : [];

                /**
                 * @psalm-suppress TaintedInput see the EXPLAIN above
                 */
                $result = $connection->executeQuery('SELECT * FROM ('.$sql.') AS checked_query LIMIT 0');
                $columns = [];
                for ($index = 0; $index < $result->columnCount(); ++$index) {
                    $columns[] = $result->getColumnName($index);
                }

                return PlanInspector::inspectPlan($plan, $columns, $kind);
            });
        } catch (DbalException $exception) {
            $parameters = ['message' => $this->message($exception)];
            // insufficient_privilege: the column privileges of the export role refuse a table or column (#1636).
            if ($exception instanceof DriverException && self::INSUFFICIENT_PRIVILEGE === $exception->getSQLState()) {
                return [new QueryViolation(QueryViolation::COLUMN_NOT_GRANTED, $parameters)];
            }

            return [new QueryViolation(QueryViolation::SQL_ERROR, $parameters)];
        }
    }

    /** The database's own message without the driver prefix, short enough to show. */
    private function message(\Throwable $exception): string
    {
        $message = $exception->getPrevious()?->getMessage() ?? $exception->getMessage();

        return mb_substr(trim((string) preg_replace('/^SQLSTATE\[[^\]]+\]:\s*/', '', $message)), 0, 500);
    }
}
