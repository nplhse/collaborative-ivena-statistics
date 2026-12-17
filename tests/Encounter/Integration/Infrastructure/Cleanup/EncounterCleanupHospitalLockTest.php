<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Integration\Infrastructure\Cleanup;

use App\Tests\Support\Encounter\TwoSessionEncounterFixtures;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * EncounterCleanup meets a write that holds the hospital lock (EncounterHospitalLock, #1300): it waits for the write
 * and keeps the encounter that got its record meanwhile. The concurrent insert of the same visit is tested in
 * plugins/ed-visit/tests/Integration/Infrastructure/ConcurrentEncounterInsertTest.
 */
#[ResetDatabase]
#[RequiresPhpExtension('pgsql')]
final class EncounterCleanupHospitalLockTest extends KernelTestCase
{
    use TwoSessionEncounterFixtures;

    /** Started by bin/console; a cold test cache needs a while before the command reaches the lock. */
    private const int CLEANUP_START_TIMEOUT_SECONDS = 30;

    private ?\PgSql\Connection $writer = null;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->commitTwoSessionFixture();
    }

    #[\Override]
    protected function tearDown(): void
    {
        if ($this->writer instanceof \PgSql\Connection) {
            pg_close($this->writer);
            $this->writer = null;
        }

        $this->removeTwoSessionFixture();
        parent::tearDown();
    }

    public function testTheCleanupWaitsForAWriteThatHoldsTheHospitalLockAndKeepsItsEncounter(): void
    {
        $hospital = $this->committed()['hospital'];
        $encounter = (int) $this->setup->fetchOne(
            "INSERT INTO encounter (hospital_id, key_generation, case_key, anchor_at, age, sex, created_at) VALUES (?, 1, ?, '2026-10-12 23:58:00', 70, 'M', '2026-11-01 12:00:00') RETURNING id",
            [$hospital, hash('sha256', 'case|race')],
        );
        // A write path: hospital lock, then a visit of the test schema `test_visit` for the empty encounter, not yet committed.
        $writer = $this->pgsqlConnection();
        $this->writer = $writer;
        pg_query($writer, 'BEGIN');
        pg_query_params($writer, 'SELECT pg_advisory_xact_lock(1307, $1)', [$hospital]);
        pg_query_params(
            $writer,
            "INSERT INTO test_visit (hospital_id, key_generation, import_id, encounter_id, visit_fingerprint, arrived_at) VALUES ($1, 1, $2, $3, $4, '2026-10-12 23:58:00')",
            [$hospital, $this->committed()['import'], $encounter, hash('sha256', 'test-visit|race')],
        );
        // The cleanup runs as its own process with its own connection, as the scheduled job does.
        $process = proc_open(
            [\PHP_BINARY, 'bin/console', 'app:encounter:clean-up', '--hospital='.$hospital, '--apply', '--env=test', '--no-interaction'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            \dirname(__DIR__, 5),
        );
        self::assertIsResource($process);
        $this->waitUntil(
            fn (): bool => 0 < (int) $this->setup->fetchOne("SELECT COUNT(*) FROM pg_locks WHERE locktype = 'advisory' AND classid = 1307 AND objid = ? AND NOT granted", [$hospital]),
            self::CLEANUP_START_TIMEOUT_SECONDS,
            'The cleanup did not wait for the hospital lock.',
        );
        self::assertTrue(proc_get_status($process)['running'], 'The cleanup waits for the hospital lock.');

        pg_query($writer, 'COMMIT');
        $output = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        self::assertSame(0, $exitCode, $output);
        self::assertSame(1, (int) $this->setup->fetchOne('SELECT COUNT(*) FROM encounter WHERE id = ?', [$encounter]), 'The encounter now has its visit and stays.');
        self::assertSame(1, (int) $this->setup->fetchOne('SELECT COUNT(*) FROM test_visit WHERE encounter_id = ?', [$encounter]));
    }
}
