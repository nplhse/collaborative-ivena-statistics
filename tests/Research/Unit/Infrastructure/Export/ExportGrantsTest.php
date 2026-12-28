<?php

declare(strict_types=1);

namespace App\Tests\Research\Unit\Infrastructure\Export;

use App\Research\Application\Export\ExportAllowlist;
use App\Research\Infrastructure\Export\ExportGrants;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The statements that limit the export role (#1636): everything is revoked first, then only the allowlisted columns
 * are granted. Every allowlisted table has the single column `id`, except allocation and indication_raw.
 */
#[CoversClass(ExportGrants::class)]
final class ExportGrantsTest extends TestCase
{
    public function testEveryOwnedTableIsRevokedBeforeAnythingIsGranted(): void
    {
        $owned = [...ExportAllowlist::TABLES, 'user'];

        $statements = ExportGrants::statements('reader', $owned, ['user_id_seq'], self::columns());

        self::assertSame('REVOKE ALL ON TABLE "allocation" FROM "reader"', $statements[0]);
        self::assertContains('REVOKE ALL ON TABLE "user" FROM "reader"', $statements);
        self::assertCount(\count($owned), $this->startingWith('REVOKE ALL ON TABLE ', $statements), 'one revoke per owned table');
    }

    public function testOwnedSequencesAreRevoked(): void
    {
        $statements = ExportGrants::statements('reader', ExportAllowlist::TABLES, ['user_id_seq'], self::columns());

        self::assertSame(['REVOKE ALL ON SEQUENCE "user_id_seq" FROM "reader"'], $this->startingWith('REVOKE ALL ON SEQUENCE ', $statements));
    }

    public function testDefaultPrivilegesAreRevokedAndTheSchemaIsUsable(): void
    {
        $statements = ExportGrants::statements('reader', ExportAllowlist::TABLES, [], self::columns());

        self::assertContains('ALTER DEFAULT PRIVILEGES IN SCHEMA public REVOKE ALL ON TABLES FROM "reader"', $statements);
        self::assertContains('ALTER DEFAULT PRIVILEGES IN SCHEMA public REVOKE ALL ON SEQUENCES FROM "reader"', $statements);
        self::assertContains('GRANT USAGE ON SCHEMA public TO "reader"', $statements);
    }

    public function testEveryAllowlistedTableGetsOneGrant(): void
    {
        $statements = ExportGrants::statements('reader', [...ExportAllowlist::TABLES, 'user'], [], self::columns());

        self::assertCount(\count(ExportAllowlist::TABLES), $this->startingWith('GRANT SELECT ', $statements));
    }

    public function testBlockedColumnsAreNotGranted(): void
    {
        $statements = ExportGrants::statements('reader', ExportAllowlist::TABLES, [], self::columns());

        // notes and case_id_hash are blocked for allocation, created_by_id in every table.
        self::assertContains('GRANT SELECT ("id", "hospital_id", "urgency") ON TABLE "allocation" TO "reader"', $statements);
        self::assertContains('GRANT SELECT ("id", "code") ON TABLE "indication_raw" TO "reader"', $statements);
    }

    public function testNoTableOutsideTheAllowlistIsGranted(): void
    {
        $statements = ExportGrants::statements('reader', [...ExportAllowlist::TABLES, 'user'], [], self::columns() + ['user' => ['id', 'username']]);

        self::assertSame([], array_values(array_filter($this->startingWith('GRANT SELECT ', $statements), static fn (string $statement): bool => str_contains($statement, '"user"'))));
    }

    public function testReferringHospitalTermsStayOutOfTheExport(): void
    {
        self::assertNotContains('referring_term', ExportAllowlist::TABLES);
        self::assertNotContains('allocation_referring_term', ExportAllowlist::TABLES);
    }

    public function testIdentifiersAreQuoted(): void
    {
        $statements = ExportGrants::statements('odd"role', ExportAllowlist::TABLES, [], self::columns());

        self::assertContains('GRANT USAGE ON SCHEMA public TO "odd""role"', $statements);
    }

    public function testATableWithOnlyBlockedColumnsGetsNoGrant(): void
    {
        $columns = ['indication_raw' => ['review_comment', 'reviewed_by_id']] + self::columns();

        $statements = ExportGrants::statements('reader', ExportAllowlist::TABLES, [], $columns);

        self::assertSame([], array_filter($statements, static fn (string $statement): bool => str_contains($statement, 'ON TABLE "indication_raw" TO')));
    }

    /**
     * @return iterable<string, array{list<string>, array<string, list<string>>}>
     */
    public static function missingTableProvider(): iterable
    {
        yield 'not owned' => [array_values(array_diff(ExportAllowlist::TABLES, ['hospital'])), self::columns()];
        yield 'without columns' => [ExportAllowlist::TABLES, ['hospital' => []] + self::columns()];
    }

    /**
     * @param list<string>                $owned
     * @param array<string, list<string>> $columns
     */
    #[DataProvider('missingTableProvider')]
    public function testAMissingAllowlistedTableStopsEverything(array $owned, array $columns): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('"hospital"');

        ExportGrants::statements('reader', $owned, [], $columns);
    }

    /**
     * @param list<string> $statements
     *
     * @return list<string>
     */
    private function startingWith(string $prefix, array $statements): array
    {
        return array_values(array_filter($statements, static fn (string $statement): bool => str_starts_with($statement, $prefix)));
    }

    /** @return array<string, list<string>> */
    private static function columns(): array
    {
        $columns = array_fill_keys(ExportAllowlist::TABLES, ['id']);
        $columns['allocation'] = ['id', 'hospital_id', 'urgency', 'notes', 'case_id_hash', 'created_by_id'];
        $columns['indication_raw'] = ['id', 'code', 'review_comment', 'reviewed_by_id'];

        return $columns;
    }
}
