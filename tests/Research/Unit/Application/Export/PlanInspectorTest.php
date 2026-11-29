<?php

declare(strict_types=1);

namespace App\Tests\Research\Unit\Application\Export;

use App\Research\Application\Export\PlanInspector;
use App\Research\Application\Export\QueryViolation;
use App\Research\Domain\Enum\QueryKind;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The allowlist check of export queries with small, hand-made EXPLAIN plans (ADR 045).
 */
final class PlanInspectorTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function reservedColumnsNotDerivedFromTheGrouping(): iterable
    {
        yield 'a constant' => ["'{1,2,3}'::integer[]"];
        yield 'a list without DISTINCT' => ['array_agg(a.hospital_id)'];
        yield 'the ids of another table' => ['array_agg(DISTINCT h.id)'];
        yield 'a filtered list' => ['array_agg(DISTINCT a.hospital_id) FILTER (WHERE (a.age > 80))'];
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function plansWithTheHospitalListBelowTheTop(): iterable
    {
        // Postgres renames the inner alias (a_1); the outer one names the subquery, not a table.
        $inner = [
            'Node Type' => 'Aggregate',
            'Output' => ['a_1.urgency', 'a_1.hospital_id', 'count(*)'],
            'Plans' => [['Node Type' => 'Seq Scan', 'Relation Name' => 'allocation', 'Schema' => 'public', 'Alias' => 'a_1', 'Output' => ['a_1.urgency', 'a_1.hospital_id']]],
        ];
        $subquery = ['Node Type' => 'Subquery Scan', 'Alias' => 'a', 'Output' => ['a.urgency', 'a.n', 'a.hospital_id'], 'Plans' => [$inner]];

        yield 'regrouped subquery' => [['Node Type' => 'Aggregate', 'Output' => ['a.urgency', 'sum(a.n)', 'array_agg(DISTINCT a.hospital_id)'], 'Plans' => [$subquery]]];
        yield 'subquery on top' => [[
            'Node Type' => 'Subquery Scan',
            'Alias' => 'x',
            'Output' => ['x.urgency', 'x.n', 'x.ids'],
            'Plans' => [[
                'Node Type' => 'Aggregate',
                'Output' => ['a.urgency', 'count(*)', 'array_agg(DISTINCT a.hospital_id)', 'a.hospital_id'],
                'Plans' => [['Node Type' => 'Seq Scan', 'Relation Name' => 'allocation', 'Schema' => 'public', 'Alias' => 'a', 'Output' => ['a.urgency', 'a.hospital_id']]],
            ]],
        ]];
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function nodesAboveTheGroupingThatAreNoPassThrough(): iterable
    {
        $aggregate = self::aggregate(['h.location', 'count(*)', 'array_agg(DISTINCT a.hospital_id)']);
        $passedOn = ['h.location', '(count(*))', '(array_agg(DISTINCT a.hospital_id))'];

        yield 'changed column' => [['Node Type' => 'Sort', 'Output' => ['h.location', '(count(*))', "'{1,2,3}'::integer[]"], 'Plans' => [$aggregate]]];
        yield 'no child' => [['Node Type' => 'Limit', 'Output' => $passedOn]];
        // SELECT DISTINCT adds a Unique node, which is not a pure pass-through.
        yield 'unique' => [['Node Type' => 'Unique', 'Output' => $passedOn, 'Plans' => [$aggregate]]];
    }

    /**
     * @return iterable<string, array{string, list<array{string, array<string, string>}>}>
     */
    public static function texts(): iterable
    {
        yield 'a WITH query' => ["WITH m AS (SELECT 1) SELECT * FROM m;\n", []];
        yield 'a DELETE' => ['DELETE FROM allocation', [['not_select', []]]];
        yield 'two statements' => ['SELECT 1; SELECT 2', [['several_statements', []]]];
        yield 'denied functions' => [
            "SELECT query_to_xml('select * from \"user\"', true, true, ''), pg_read_file('x')",
            [['denied_function', ['function' => 'query_to_xml']], ['denied_function', ['function' => 'pg_read_file']]],
        ];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function hiddenDeniedFunctions(): iterable
    {
        yield 'behind a comment' => ["SELECT query_to_xml/**/('select 1', true, true, '') AS x"];
        yield 'as a quoted identifier' => ["SELECT \"query_to_xml\"('select 1', true, true, '') AS x"];
        yield 'quoted with a schema' => ["SELECT pg_catalog.\"pg_read_file\"('x') AS x"];
        yield 'behind a line comment' => ["SELECT set_config -- comment\n ('statement_timeout', '0', true) AS x"];
        yield 'behind a nested comment' => ["SELECT query_to_xml/* a /* nested */ comment */('select 1', true, true, '') AS x"];
    }

    /**
     * @return iterable<string, array{string, array{string, bool}}>
     */
    public static function lexedTexts(): iterable
    {
        yield 'escaped quotes in a literal and an identifier' => ['SELECT \'it\'\'s pg_read_file(\' AS a, "b""c" AS d', ['SELECT \'\' AS a,  b"c  AS d', false]];
        yield 'a comment that is never closed' => ['SELECT /* never closed pg_read_file(', ['SELECT  ', false]];
        yield 'a dollar quote that is never closed' => ['SELECT $x$ never closed pg_read_file(', ["SELECT ''", false]];
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function textsToNormalize(): iterable
    {
        yield 'already normal' => ['SELECT 1', 'SELECT 1'];
        yield 'surrounding space' => ["  SELECT 1 \n", 'SELECT 1'];
        yield 'trailing semicolons' => ["SELECT 1;\n;  ", 'SELECT 1'];
        yield 'a semicolon inside stays' => ['SELECT 1; SELECT 2;', 'SELECT 1; SELECT 2'];
    }

    public function testAnAggregatedQueryOnAllowedTablesPasses(): void
    {
        $plan = self::aggregate(['h.location', 'count(*)', 'array_agg(DISTINCT a.hospital_id)'], filter: "(a.arrival_at >= '2024-01-01')");

        $violations = PlanInspector::inspectPlan($plan, ['location', 'n', '_hospital_ids'], QueryKind::Aggregated);

        self::assertSame([], $violations);
    }

    public function testABlockedColumnIsRefusedEvenInAFilter(): void
    {
        $plan = self::aggregate(['h.location', 'count(*)', 'array_agg(DISTINCT a.hospital_id)'], filter: '(a.notes IS NULL)');

        $violations = PlanInspector::inspectPlan($plan, ['location', 'n', '_hospital_ids'], QueryKind::Aggregated);

        self::assertSame([['column', ['column' => 'allocation.notes']]], $this->codes($violations));
    }

    public function testAScanBelowTheTopThatReturnsTheWholeRowIsNoReference(): void
    {
        // After a table rewrite Postgres lets the scan return the whole row (physical target list); the join above
        // names the columns the query uses.
        $plan = self::aggregate(['h.location', 'count(*)', 'array_agg(DISTINCT a.hospital_id)']);
        $plan['Plans'][0]['Plans'][0]['Output'] = ['a.id', 'a.hospital_id', 'a.case_id_hash', 'a.notes', 'a.public_id'];

        $violations = PlanInspector::inspectPlan($plan, ['location', 'n', '_hospital_ids'], QueryKind::Aggregated);

        self::assertSame([], $violations);
    }

    public function testABlockedColumnPassedOnAboveAScanIsStillRefused(): void
    {
        // SELECT s.notes FROM (SELECT a.notes FROM allocation a LIMIT 10) s: the limit returns what the scan read.
        $plan = [
            'Node Type' => 'Subquery Scan',
            'Alias' => 's',
            'Output' => ['s.notes'],
            'Plans' => [[
                'Node Type' => 'Limit',
                'Output' => ['a.notes'],
                'Plans' => [['Node Type' => 'Seq Scan', 'Relation Name' => 'allocation', 'Schema' => 'public', 'Alias' => 'a', 'Output' => ['a.notes']]],
            ]],
        ];

        $violations = PlanInspector::inspectPlan($plan, ['notes', '_hospital_id'], QueryKind::SingleCases);

        self::assertContains(['column', ['column' => 'allocation.notes']], $this->codes($violations));
    }

    public function testATableOutsideTheAllowlistIsRefused(): void
    {
        $plan = ['Node Type' => 'Seq Scan', 'Relation Name' => 'user', 'Schema' => 'public', 'Alias' => 'u', 'Output' => ['u.username']];

        $violations = PlanInspector::inspectPlan($plan, ['username'], QueryKind::Aggregated);

        self::assertSame([['table', ['table' => 'user']], ['reserved_missing', ['column' => '_hospital_ids']]], $this->codes($violations));
    }

    public function testAHospitalIdMayNotBeReturnedAsSuch(): void
    {
        $plan = self::aggregate(['a.hospital_id', 'count(*)', 'array_agg(DISTINCT a.hospital_id)']);

        $violations = PlanInspector::inspectPlan($plan, ['hospital_id', 'n', '_hospital_ids'], QueryKind::Aggregated);

        self::assertSame([['internal_output', ['column' => 'hospital_id']]], $this->codes($violations));
    }

    public function testASingleCaseQueryReturnsTheHospitalInItsReservedColumn(): void
    {
        $plan = ['Node Type' => 'Seq Scan', 'Relation Name' => 'allocation', 'Schema' => 'public', 'Alias' => 'a', 'Output' => ['a.age', 'a.hospital_id']];

        $violations = PlanInspector::inspectPlan($plan, ['age', '_hospital_id'], QueryKind::SingleCases);

        self::assertSame([], $violations);
    }

    public function testASingleCaseQueryWithoutTheReservedColumnIsRefused(): void
    {
        $plan = ['Node Type' => 'Result', 'Output' => ['1']];

        $violations = PlanInspector::inspectPlan($plan, ['one'], QueryKind::SingleCases);

        self::assertSame([['reserved_missing', ['column' => '_hospital_id']]], $this->codes($violations));
    }

    public function testUserReferencesAreBlockedInEveryTable(): void
    {
        $plan = ['Node Type' => 'Seq Scan', 'Relation Name' => 'indication_raw', 'Schema' => 'public', 'Alias' => 'i', 'Output' => ['i.code', 'i.reviewed_by_id']];

        $violations = PlanInspector::inspectPlan($plan, ['code', 'reviewer', '_hospital_ids'], QueryKind::Aggregated);

        self::assertContains(['column', ['column' => 'indication_raw.reviewed_by_id']], $this->codes($violations));
    }

    public function testWithASingleTableBareColumnNamesCount(): void
    {
        // Postgres omits the alias when the query reads only one table.
        $plan = [
            'Node Type' => 'Aggregate',
            'Output' => ['hospital_id', 'count(*)', 'array_agg(DISTINCT hospital_id)'],
            'Plans' => [['Node Type' => 'Seq Scan', 'Relation Name' => 'allocation', 'Schema' => 'public', 'Alias' => 'a', 'Output' => ['hospital_id', 'notes'], 'Filter' => "(notes <> 'case_id_hash'::text)"]],
        ];

        $violations = PlanInspector::inspectPlan($plan, ['hospital_id', 'n', '_hospital_ids'], QueryKind::Aggregated);

        self::assertSame(
            [['column', ['column' => 'allocation.notes']], ['internal_output', ['column' => 'hospital_id']]],
            $this->codes($violations),
            'the literal "case_id_hash" is data, not a reference',
        );
    }

    #[DataProvider('reservedColumnsNotDerivedFromTheGrouping')]
    public function testTheReservedColumnMayNotBeAConstantOrAnotherAggregate(string $expression): void
    {
        $plan = self::aggregate(['h.location', 'count(*)', $expression]);

        $violations = PlanInspector::inspectPlan($plan, ['location', 'n', '_hospital_ids'], QueryKind::Aggregated);

        self::assertSame([['reserved_not_derived', ['column' => '_hospital_ids']]], $this->codes($violations));
    }

    /**
     * @param array<string, mixed> $plan
     */
    #[DataProvider('plansWithTheHospitalListBelowTheTop')]
    public function testTheReservedColumnMustComeFromTheTopGrouping(array $plan): void
    {
        $violations = PlanInspector::inspectPlan($plan, ['urgency', 'n', '_hospital_ids'], QueryKind::Aggregated);

        self::assertSame([['reserved_not_derived', ['column' => '_hospital_ids']]], $this->codes($violations));
    }

    public function testSortAndLimitAboveTheGroupingPassTheReservedColumnOn(): void
    {
        $aggregate = self::aggregate(['h.location', 'count(*)', 'array_agg(DISTINCT a.hospital_id)']);
        $passedOn = ['h.location', '(count(*))', '(array_agg(DISTINCT a.hospital_id))'];
        $plan = ['Node Type' => 'Limit', 'Output' => $passedOn, 'Plans' => [['Node Type' => 'Sort', 'Output' => $passedOn, 'Plans' => [$aggregate]]]];

        $violations = PlanInspector::inspectPlan($plan, ['location', 'n', '_hospital_ids'], QueryKind::Aggregated);

        self::assertSame([], $violations);
    }

    /**
     * @param array<string, mixed> $plan
     */
    #[DataProvider('nodesAboveTheGroupingThatAreNoPassThrough')]
    public function testANodeAboveTheGroupingThatChangesTheColumnsIsNotAPassThrough(array $plan): void
    {
        $violations = PlanInspector::inspectPlan($plan, ['location', 'n', '_hospital_ids'], QueryKind::Aggregated);

        self::assertSame([['reserved_not_derived', ['column' => '_hospital_ids']]], $this->codes($violations));
    }

    public function testWithASingleTableTheBareHospitalListPasses(): void
    {
        $plan = $this->singleTableAggregate('count(*)');

        $violations = PlanInspector::inspectPlan($plan, ['urgency', 'n', '_hospital_ids'], QueryKind::Aggregated);

        self::assertSame([], $violations);
    }

    public function testWithASingleTableABareHospitalFilterInAResultColumnIsRefused(): void
    {
        $plan = $this->singleTableAggregate('count(*) FILTER (WHERE (hospital_id = 1))');

        $violations = PlanInspector::inspectPlan($plan, ['urgency', 'n', '_hospital_ids'], QueryKind::Aggregated);

        self::assertSame([['hospital_dependent_output', ['column' => 'n']]], $this->codes($violations));
    }

    public function testAResultColumnMayNotBeComputedFromSingleHospitals(): void
    {
        $plan = self::aggregate([
            'h.location',
            'count(*) FILTER (WHERE (h.id = 3))',
            'sum(CASE WHEN (a.hospital_id = 7) THEN 1 ELSE 0 END)',
            "count(*) FILTER (WHERE (a.transport_type = 'id'::text))",
            'array_agg(DISTINCT a.hospital_id)',
        ]);

        $violations = PlanInspector::inspectPlan($plan, ['location', 'only_three', 'only_seven', 'ground', '_hospital_ids'], QueryKind::Aggregated);

        self::assertSame(
            [['hospital_dependent_output', ['column' => 'only_three']], ['hospital_dependent_output', ['column' => 'only_seven']]],
            $this->codes($violations),
        );
    }

    public function testAFilterOnHospitalsBeforeTheGroupingIsAllowed(): void
    {
        // A WHERE on hospitals limits the listed hospitals as well, so the minimum still counts the right ones.
        $plan = self::aggregate(['h.location', 'count(*)', 'array_agg(DISTINCT a.hospital_id)'], filter: '(a.hospital_id = ANY (\'{1,2,3}\'::integer[]))');

        $violations = PlanInspector::inspectPlan($plan, ['location', 'n', '_hospital_ids'], QueryKind::Aggregated);

        self::assertSame([], $violations);
    }

    /**
     * @param list<array{string, array<string, string>}> $expected
     */
    #[DataProvider('texts')]
    public function testTheTextIsOneSelectWithoutDeniedFunctions(string $sql, array $expected): void
    {
        $violations = PlanInspector::inspectText($sql);

        self::assertSame($expected, $this->codes($violations));
    }

    #[DataProvider('hiddenDeniedFunctions')]
    public function testDeniedFunctionsAreFoundBehindCommentsAndQuotes(string $sql): void
    {
        $violations = PlanInspector::inspectText($sql);

        self::assertContains('denied_function', array_column($this->codes($violations), 0));
    }

    public function testUnicodeEscapesAreRefused(): void
    {
        $violations = PlanInspector::inspectText('SELECT U&"\0070g_sleep"(1) AS x');

        self::assertSame([['unicode_escape', []]], $this->codes($violations));
    }

    public function testNamesInsideStringLiteralsAreNotCalls(): void
    {
        $violations = PlanInspector::inspectText("SELECT 'pg_read_file(' AS a, \$tag\$set_config(\$tag\$ AS b, E'it\\'s query_to_xml(' AS c");

        self::assertSame([], $violations);
    }

    /**
     * @param array{string, bool} $expected
     */
    #[DataProvider('lexedTexts')]
    public function testTheLexerKeepsEscapedQuotesInsideLiteralsAndIdentifiers(string $sql, array $expected): void
    {
        $code = PlanInspector::code($sql);

        self::assertSame($expected, $code);
    }

    #[DataProvider('textsToNormalize')]
    public function testTheTextIsStoredWithoutTrailingSemicolonsAndSpace(string $sql, string $expected): void
    {
        $normalized = PlanInspector::normalize($sql);

        self::assertSame($expected, $normalized);
    }

    /**
     * An aggregate over a join of allocation (a) and hospital (h), like Postgres prints it.
     *
     * @param list<string> $output
     *
     * @return array<string, mixed>
     */
    private static function aggregate(array $output, string $filter = ''): array
    {
        return [
            'Node Type' => 'Aggregate',
            'Output' => $output,
            'Group Key' => ['h.location'],
            'Plans' => [[
                'Node Type' => 'Hash Join',
                'Output' => ['h.location', 'a.hospital_id'],
                'Hash Cond' => '(a.hospital_id = h.id)',
                'Plans' => [
                    ['Node Type' => 'Seq Scan', 'Relation Name' => 'allocation', 'Schema' => 'public', 'Alias' => 'a', 'Output' => ['a.hospital_id'], 'Filter' => $filter],
                    ['Node Type' => 'Seq Scan', 'Relation Name' => 'hospital', 'Schema' => 'public', 'Alias' => 'h', 'Output' => ['h.location', 'h.id']],
                ],
            ]],
        ];
    }

    /**
     * An aggregate over allocation alone; Postgres prints the columns without the alias.
     *
     * @return array<string, mixed>
     */
    private function singleTableAggregate(string $count): array
    {
        return [
            'Node Type' => 'Aggregate',
            'Output' => ['urgency', $count, 'array_agg(DISTINCT hospital_id)'],
            'Plans' => [['Node Type' => 'Seq Scan', 'Relation Name' => 'allocation', 'Schema' => 'public', 'Alias' => 'a', 'Output' => ['urgency', 'hospital_id']]],
        ];
    }

    /**
     * @param list<QueryViolation> $violations
     *
     * @return list<array{string, array<string, string>}>
     */
    private function codes(array $violations): array
    {
        return array_map(static fn (QueryViolation $violation): array => [$violation->code, $violation->parameters], $violations);
    }
}
