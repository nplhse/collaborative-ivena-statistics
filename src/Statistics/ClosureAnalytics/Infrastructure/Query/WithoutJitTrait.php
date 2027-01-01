<?php

declare(strict_types=1);

namespace App\Statistics\ClosureAnalytics\Infrastructure\Query;

/** Fetch methods for queries over {@see ClosureTemporalSql::base()} or the hourly closure volume, see {@see withoutJit()}. Needs a property `$connection`. */
trait WithoutJitTrait
{
    /**
     * @param array<string, mixed> $params
     * @param array<string, mixed> $types
     */
    private function fetchOneWithoutJit(string $sql, array $params, array $types): mixed
    {
        return $this->withoutJit(fn (): mixed => $this->connection->fetchOne($sql, $params, $types));
    }

    /**
     * @param array<string, mixed> $params
     * @param array<string, mixed> $types
     *
     * @return array<string, mixed>|false
     */
    private function fetchAssociativeWithoutJit(string $sql, array $params, array $types): array|false
    {
        return $this->withoutJit(fn (): array|false => $this->connection->fetchAssociative($sql, $params, $types));
    }

    /**
     * @param array<string, mixed> $params
     * @param array<string, mixed> $types
     *
     * @return list<array<string, mixed>>
     */
    private function fetchAllAssociativeWithoutJit(string $sql, array $params, array $types): array
    {
        return $this->withoutJit(fn (): array => $this->connection->fetchAllAssociative($sql, $params, $types));
    }

    /**
     * Runs a query over {@see ClosureTemporalSql::base()} with JIT compilation switched off (#2589). The planner
     * overestimated the base by far, so PostgreSQL compiled every query with JIT: about 0.65 s of compilation for a
     * query that runs about 1 s. The base no longer joins the sources (#2740), but larger queries over it can still
     * pass the JIT threshold. `SET LOCAL` ends with the transaction.
     *
     * @template T
     *
     * @param \Closure(): T $query
     *
     * @return T
     */
    private function withoutJit(\Closure $query): mixed
    {
        return $this->connection->transactional(function () use ($query): mixed {
            $this->connection->executeStatement('SET LOCAL jit = off');

            return $query();
        });
    }
}
