<?php

declare(strict_types=1);

namespace App\Tests\Shared\Integration\Audit;

use App\Shared\Infrastructure\Audit\Entity\AuditEntry;
use App\Shared\Infrastructure\Audit\Query\AuditDerivedColumnsBackfillQuery;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * Rows are inserted the way entries looked before ADR 025: no intent, no outcome, request_id_kind from the
 * column default. The SQL backfill must reach the same values as AuditEntry::intentFrom()/outcomeFrom().
 */
#[ResetDatabase]
final class AuditDerivedColumnsBackfillQueryTest extends KernelTestCase
{
    private Connection $connection;

    private AuditDerivedColumnsBackfillQuery $query;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = self::getContainer()->get(Connection::class);
        $this->query = self::getContainer()->get(AuditDerivedColumnsBackfillQuery::class);
    }

    /**
     * label => [label, action, metadata].
     *
     * @return array<string, array{string, string, array<string, mixed>|null}>
     */
    public static function legacyRows(): array
    {
        return [
            'no metadata' => ['no metadata', 'create', null],
            'intent' => ['intent', 'update', ['intent' => 'user.admin.updated', 'clientIp' => '1.2.3.4']],
            'empty intent' => ['empty intent', 'update', ['intent' => '']],
            'array intent' => ['array intent', 'update', ['intent' => ['x']]],
            'failed import run' => ['failed import run', 'update', ['intent' => 'import.run.failed', 'intent_metadata' => ['reason' => 'boom']]],
            'finished import run' => ['finished import run', 'update', ['intent' => 'import.run.finished']],
            'failed reminder delivery' => ['failed reminder delivery', 'update', ['intent' => 'hospital.reminder_failed', 'intent_metadata' => ['reason' => 'transport_failed']]],
            'export ok' => ['export ok', 'export', ['blocked' => false, 'success' => true]],
            'export failed' => ['export failed', 'export', ['blocked' => false, 'success' => false]],
            'export blocked' => ['export blocked', 'export', ['blocked' => true, 'success' => false]],
            'export without flags' => ['export without flags', 'export', ['rowCount' => 1]],
            'string flags are not booleans' => ['string flags are not booleans', 'export', ['blocked' => 'true', 'success' => 'true']],
            'download with success key' => ['download with success key', 'download', ['intent' => 'import.source_file.downloaded', 'success' => true]],
        ];
    }

    public function testCountsTheRowsWithAnIntentToFill(): void
    {
        $this->insertAllLegacyRows();

        $missing = $this->query->countMissingIntent();

        // user.admin.updated, import.run.failed, import.run.finished, hospital.reminder_failed,
        // import.source_file.downloaded
        self::assertSame(5, $missing);
    }

    public function testCountsTheRowsWithAnOutcomeToFill(): void
    {
        $this->insertAllLegacyRows();

        $missing = $this->query->countMissingOutcome();

        // failed import run, failed reminder delivery, export ok, export failed, export blocked
        self::assertSame(5, $missing);
    }

    public function testFillIntentUpdatesEveryRowWithAnIntent(): void
    {
        $this->insertAllLegacyRows();

        $filled = $this->query->fillIntent();

        self::assertSame(5, $filled);
    }

    public function testFillOutcomeUpdatesEveryRowWithAnOutcome(): void
    {
        $this->insertAllLegacyRows();

        $filled = $this->query->fillOutcome();

        self::assertSame(5, $filled);
    }

    /**
     * @param array<string, mixed>|null $metadata
     */
    #[DataProvider('legacyRows')]
    public function testBackfillMatchesTheEntityRules(string $label, string $action, ?array $metadata): void
    {
        $this->insertLegacyRow($label, $action, $metadata);

        $this->backfill();

        self::assertSame(
            [
                'intent' => AuditEntry::intentFrom($metadata),
                'outcome' => AuditEntry::outcomeFrom($action, $metadata),
                'request_id_kind' => AuditEntry::REQUEST_ID_LEGACY,
                'session_ref' => null,
            ],
            $this->connection->fetchAssociative(
                'SELECT intent, outcome, request_id_kind, session_ref FROM audit_log WHERE entity_id = :label',
                ['label' => $label],
            ),
        );
    }

    public function testNoIntentIsMissingAfterTheBackfill(): void
    {
        $this->insertAllLegacyRows();
        $this->backfill();

        $missing = $this->query->countMissingIntent();

        self::assertSame(0, $missing);
    }

    public function testNoOutcomeIsMissingAfterTheBackfill(): void
    {
        $this->insertAllLegacyRows();
        $this->backfill();

        $missing = $this->query->countMissingOutcome();

        self::assertSame(0, $missing);
    }

    public function testASecondIntentFillChangesNoRow(): void
    {
        $this->insertAllLegacyRows();
        $this->backfill();

        $filled = $this->query->fillIntent();

        self::assertSame(0, $filled);
    }

    public function testASecondOutcomeFillChangesNoRow(): void
    {
        $this->insertAllLegacyRows();
        $this->backfill();

        $filled = $this->query->fillOutcome();

        self::assertSame(0, $filled);
    }

    public function testBackfillLeavesEverythingElseUnchanged(): void
    {
        $this->insertLegacyRow('snapshot', 'update', ['intent' => 'import.run.failed', 'clientIp' => '1.2.3.4']);
        $sql = 'SELECT occurred_at, request_id, actor_id, origin, action, entity_class, entity_id, changes::text, metadata::text FROM audit_log';
        $before = $this->connection->fetchAllAssociative($sql);

        $this->backfill();

        self::assertSame($before, $this->connection->fetchAllAssociative($sql));
    }

    /** The backfill command fills both columns in one run. */
    private function backfill(): void
    {
        $this->query->fillIntent();
        $this->query->fillOutcome();
    }

    private function insertAllLegacyRows(): void
    {
        foreach (self::legacyRows() as [$label, $action, $metadata]) {
            $this->insertLegacyRow($label, $action, $metadata);
        }
    }

    /**
     * @param array<string, mixed>|null $metadata
     */
    private function insertLegacyRow(string $label, string $action, ?array $metadata): void
    {
        $this->connection->executeStatement(
            'INSERT INTO audit_log (occurred_at, request_id, actor_id, origin, action, entity_class, entity_id, changes, metadata)
             VALUES (:at, :rid, NULL, :origin, :action, :class, :label, :changes, :metadata)',
            [
                'at' => '2026-06-01 10:00:00',
                'rid' => 'legacy-'.md5($label),
                'origin' => 'http',
                'action' => $action,
                'class' => 'App\Example',
                'label' => $label,
                'changes' => '{"name":{"old":"a","new":"b"}}',
                'metadata' => null === $metadata ? null : json_encode($metadata, \JSON_THROW_ON_ERROR),
            ],
        );
    }
}
