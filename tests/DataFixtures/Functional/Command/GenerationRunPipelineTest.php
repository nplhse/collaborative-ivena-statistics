<?php

declare(strict_types=1);

namespace App\Tests\DataFixtures\Functional\Command;

use App\DataFixtures\Generator\Application\SyntheticImportMarker;
use App\Tests\DataFixtures\Support\GeneratedDataQueries;
use App\Tests\Support\DataFixtures\LoadsFixtureGroups;
use DAMA\DoctrineTestBundle\PHPUnit\ShareSetUpBeforeClassChanges;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * A tracked run goes through the same projections as the synchronous path (#791, ADR 023). In tests the
 * background messages are handled at once, so the run is finished when the command returns. Only the test that
 * checks the KPIs of all upload days loads the test preset `minimal`; the others need the participating hospitals.
 */
#[ResetDatabase]
#[ShareSetUpBeforeClassChanges]
final class GenerationRunPipelineTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use GeneratedDataQueries;
    use LoadsFixtureGroups;

    /** The generated period ends yesterday, on 2026-09-30. */
    private const string NOW = '2026-10-01 10:00:00';

    private const string MONTH = '2026-08';

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::mockTime(new \DateTimeImmutable(self::NOW));
        self::loadFixtureGroupsForTheClass(['participation']);
    }

    #[\Override]
    protected function setUp(): void
    {
        self::mockTime(new \DateTimeImmutable(self::NOW));
        self::bootKernel();
    }

    public function testNotifyNeedsAsync(): void
    {
        [$hospital] = $this->hospitalsWithoutData(1);
        $tester = $this->command('app:generate:imports');

        self::assertSame(Command::INVALID, $tester->execute(['--hospital' => [(string) $hospital], '--month' => self::MONTH, '--notify' => true, '--apply' => true]));

        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM import'));
    }

    public function testATrackedRunProjectsTheHospitalAndNotifiesItsOwner(): void
    {
        self::loadFixtureGroups(['allocations']);
        [$hospitalId, $publicId, $ownerId] = $this->hospitalWithoutTheMonth();
        $tester = $this->command('app:generate:imports');

        self::assertSame(Command::SUCCESS, $tester->execute(['--hospital' => [(string) $hospitalId], '--month' => self::MONTH, '--async' => true, '--notify' => true, '--apply' => true]), $tester->getDisplay());

        self::assertStringContainsString('app:generate:run:show', $tester->getDisplay());

        $run = $this->connection()->fetchAssociative('SELECT id, status, stage, scope, seed, notify, reason_code, settings FROM generation_run');
        self::assertIsArray($run);
        self::assertSame(['completed', 'done', 'one', true, null], [$run['status'], $run['stage'], $run['scope'], $run['notify'], $run['reason_code']]);
        self::assertSame(['command' => 'app:generate:imports', 'patterns' => 'defaults'], json_decode((string) $run['settings'], true), 'the run records its pattern source');

        $importId = $this->importId(SyntheticImportMarker::ALLOCATIONS, $publicId, self::MONTH);
        $allocations = (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM allocation WHERE import_id = :id', ['id' => $importId]);
        $hospital = $this->connection()->fetchAssociative('SELECT status, months, allocations, allocation_import_ids, projection_attempts, projection_step, projection_done, projection_total FROM generation_run_hospital WHERE run_id = :run', ['run' => $run['id']]);
        self::assertIsArray($hospital);
        self::assertSame('completed', $hospital['status']);
        self::assertSame(1, $hospital['months']);
        self::assertSame($allocations, $hospital['allocations'], 'the run counts what was written');
        self::assertSame('['.$importId.']', $hospital['allocation_import_ids']);
        self::assertSame(1, $hospital['projection_attempts']);
        self::assertSame([null, 2, 2], [$hospital['projection_step'], $hospital['projection_done'], $hospital['projection_total']], 'one allocation import plus the closures, all done');
        self::assertSame('daily KPIs', $this->connection()->fetchOne('SELECT finish_step FROM generation_run WHERE id = :run', ['run' => $run['id']]), 'the last step of the final stage');

        // The same projections as the synchronous path: one projection row per allocation, closure events.
        self::assertSame($allocations, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM allocation_stats_projection WHERE import_id = :id', ['id' => $importId]));
        self::assertGreaterThan(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM closure_event WHERE hospital_id = :id', ['id' => $hospitalId]));
        $this->assertKpisMatchTheUploads('the final stage aggregated the KPIs of the new upload day');

        $notification = $this->connection()->fetchAssociative("SELECT recipient_id, scope_reference_id, parameters FROM notification WHERE type = 'generation.completed'");
        self::assertIsArray($notification);
        self::assertSame([$ownerId, $hospitalId], [$notification['recipient_id'], $notification['scope_reference_id']]);
        self::assertStringContainsString('"months":1', (string) $notification['parameters']);
    }

    public function testShowDescribesTheLatestRun(): void
    {
        $importId = $this->trackedRun();
        $show = $this->command('app:generate:run:show');

        self::assertSame(Command::SUCCESS, $show->execute([]));

        self::assertStringContainsString('completed', $show->getDisplay());
        self::assertStringContainsString((string) $importId, $show->getDisplay());
    }

    public function testListNamesTheRun(): void
    {
        $this->trackedRun();
        $list = $this->command('app:generate:run:list');

        self::assertSame(Command::SUCCESS, $list->execute([]));

        self::assertStringContainsString((string) $this->connection()->fetchOne('SELECT id FROM generation_run'), $list->getDisplay());
    }

    public function testWithoutAsyncTheCommandStaysSynchronousAndTracksNothing(): void
    {
        [$hospital] = $this->hospitalsWithoutData(1);
        $publicId = $this->publicId($hospital);
        $tester = $this->command('app:generate:imports');

        self::assertSame(Command::SUCCESS, $tester->execute(['--hospital' => [(string) $hospital], '--month' => self::MONTH, '--apply' => true]), $tester->getDisplay());

        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM generation_run'));
        self::assertSame(0, (int) $this->connection()->fetchOne("SELECT COUNT(*) FROM notification WHERE type = 'generation.completed'"));
        self::assertGreaterThan(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM allocation_stats_projection WHERE import_id = :id', ['id' => $this->importId(SyntheticImportMarker::ALLOCATIONS, $publicId, self::MONTH)]));
    }

    public function testShowFailsWithoutARun(): void
    {
        self::assertSame(Command::FAILURE, $this->command('app:generate:run:show')->execute([]));
    }

    /**
     * A tracked run of one month for a participating hospital without data.
     *
     * @return int the id of the generated allocation import
     */
    private function trackedRun(): int
    {
        [$hospital] = $this->hospitalsWithoutData(1);
        $publicId = $this->publicId($hospital);
        $tester = $this->command('app:generate:imports');
        self::assertSame(Command::SUCCESS, $tester->execute(['--hospital' => [(string) $hospital], '--month' => self::MONTH, '--async' => true, '--apply' => true]), $tester->getDisplay());

        return $this->importId(SyntheticImportMarker::ALLOCATIONS, $publicId, self::MONTH);
    }

    /**
     * A hospital of the full load with the month removed, so the command can generate it again.
     *
     * @return array{0: int, 1: string, 2: int}
     */
    private function hospitalWithoutTheMonth(): array
    {
        $row = $this->connection()->fetchAssociative(
            "SELECT h.id, h.public_id, h.owner_id FROM import i JOIN hospital h ON h.id = i.hospital_id
             WHERE i.file_path LIKE 'synthetic/allocations/%' AND h.owner_id IS NOT NULL ORDER BY i.file_path LIMIT 1",
        );
        self::assertIsArray($row);
        $publicId = (string) $row['public_id'];
        foreach ([SyntheticImportMarker::ALLOCATIONS, SyntheticImportMarker::CLOSURES] as $type) {
            $this->deleteImport($this->importId($type, $publicId, self::MONTH));
        }

        return [(int) $row['id'], $publicId, (int) $row['owner_id']];
    }

    private function command(string $name): CommandTester
    {
        return new CommandTester(new Application(self::$kernel)->find($name));
    }
}
