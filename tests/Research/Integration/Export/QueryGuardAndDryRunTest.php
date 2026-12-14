<?php

declare(strict_types=1);

namespace App\Tests\Research\Integration\Export;

use App\Research\Application\Export\QueryViolation;
use App\Research\Domain\Enum\QueryKind;
use App\Research\Infrastructure\Export\ExportConnection;
use App\Research\Infrastructure\Export\ExportRunner;
use App\Research\Infrastructure\Export\QueryDryRunner;
use App\Research\Infrastructure\Export\QueryGuard;
use Doctrine\DBAL\Connection;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * The allowlist check and the dry run on the export connection against real EXPLAIN plans (ADR 045), with the fixture
 * of ExportFixtureTrait where a query runs. The cases here depend on the shape PostgreSQL gives the plan; the rules on
 * a given plan are in PlanInspectorTest.
 */
#[ResetDatabase]
final class QueryGuardAndDryRunTest extends KernelTestCase
{
    use ExportFixtureTrait;
    use Factories;

    private const string BY_LOCATION = 'SELECT h.location, count(*) AS allocations, array_agg(DISTINCT a.hospital_id) AS _hospital_ids FROM allocation a JOIN hospital h ON h.id = a.hospital_id GROUP BY h.location ORDER BY h.location';

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function refusedQueries(): iterable
    {
        yield 'a blocked column only in the filter' => ["SELECT count(*) AS n, array_agg(DISTINCT a.hospital_id) AS _hospital_ids FROM allocation a WHERE a.notes LIKE '%x%'", ['column']];
        yield 'a table outside the allowlist' => ['SELECT username FROM "user"', ['table', 'reserved_missing']];
        yield 'a denied function the planner keeps' => ["SELECT query_to_xml('select 1', true, true, '') AS x", ['denied_function']];
        yield 'an unknown column' => ['SELECT no_such_column FROM allocation', ['sql_error']];
        yield 'hospital lists renamed in a subquery grouped by hospital' => ['SELECT x.urgency, x.n, x.ids AS _hospital_ids FROM (SELECT a.urgency, count(*) AS n, array_agg(DISTINCT a.hospital_id) AS ids FROM allocation a GROUP BY a.urgency, a.hospital_id) x', ['reserved_not_derived']];
        yield 'a materialised CTE' => ['WITH a AS MATERIALIZED (SELECT a.urgency, a.hospital_id FROM allocation a) SELECT a.urgency, count(*) AS n, array_agg(DISTINCT a.hospital_id) AS _hospital_ids FROM a GROUP BY a.urgency', ['reserved_not_derived']];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function acceptedQueries(): iterable
    {
        yield 'grouped by location' => [self::BY_LOCATION];
        yield 'with a limit above the grouping' => [self::BY_LOCATION.' LIMIT 5'];
        yield 'an inlined CTE' => ['WITH x AS (SELECT a.urgency, a.hospital_id FROM allocation a) SELECT x.urgency, count(*) AS n, array_agg(DISTINCT x.hospital_id) AS _hospital_ids FROM x GROUP BY x.urgency'];
    }

    /**
     * Each part of the export refuses a connection that can write outside the test environment.
     *
     * @return iterable<string, array{\Closure(ExportConnection, ClockInterface): ?string}>
     */
    public static function writableConnectionRefusals(): iterable
    {
        yield 'the check' => [static fn (ExportConnection $connection): ?string => new QueryGuard($connection)->check(self::BY_LOCATION, QueryKind::Aggregated)[0]->code ?? null];
        yield 'the dry run' => [static fn (ExportConnection $connection, ClockInterface $clock): ?string => new QueryDryRunner($connection, $clock)->run(self::BY_LOCATION, QueryKind::Aggregated)->error];
        yield 'the export' => [static fn (ExportConnection $connection, ClockInterface $clock): ?string => new ExportRunner($connection, $clock)->run([], sys_get_temp_dir())->error];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('refusedQueries')]
    public function testTheCheckRefusesAQueryOnItsRealPlan(string $sql, array $expected): void
    {
        $violations = $this->guard()->check($sql, QueryKind::Aggregated);

        self::assertSame($expected, array_map(static fn (QueryViolation $violation): string => $violation->code, $violations));
    }

    #[DataProvider('acceptedQueries')]
    public function testTheCheckAcceptsAQueryOnItsRealPlan(string $sql): void
    {
        $violations = $this->guard()->check($sql, QueryKind::Aggregated);

        self::assertSame([], $violations);
    }

    public function testTheDryRunFindsTheGroupBelowTheMinimum(): void
    {
        $this->seedHospitals();

        $run = self::getContainer()->get(QueryDryRunner::class)->run(self::BY_LOCATION, QueryKind::Aggregated);

        self::assertNull($run->error);
        self::assertSame(['location', 'allocations'], $run->columns, 'the reserved column never leaves the runner');
        self::assertSame(2, $run->rows);
        self::assertSame(5, $run->hospitals);
        // Rural: one hospital (below 3); Urban: four hospitals.
        self::assertSame(1, $run->belowMinimum);
        self::assertSame([['location' => 'Rural', 'allocations' => 2]], $run->belowMinimumRows);
    }

    public function testTheDryRunCannotWrite(): void
    {
        $run = self::getContainer()->get(QueryDryRunner::class)->run("SELECT nextval('allocation_id_seq') AS n", QueryKind::Aggregated);

        self::assertStringContainsString('read-only transaction', (string) $run->error);
        self::assertSame(1, (int) self::getContainer()->get(Connection::class)->fetchOne('SELECT 1'), 'the test connection still works after the rollback');
    }

    /**
     * The test environment shares the application user and accepts it (app.research.expect_read_only: false);
     * production does not.
     *
     * @param \Closure(ExportConnection, ClockInterface): ?string $part
     */
    #[DataProvider('writableConnectionRefusals')]
    public function testAWritableConnectionIsRefusedOutsideTheTestEnvironment(\Closure $part): void
    {
        $connection = new ExportConnection(self::getContainer()->get(ManagerRegistry::class), 'configured', true);

        $refusal = $part($connection, self::getContainer()->get(ClockInterface::class));

        self::assertSame(QueryViolation::CONNECTION_WRITABLE, $refusal);
    }

    private function guard(): QueryGuard
    {
        return self::getContainer()->get(QueryGuard::class);
    }
}
