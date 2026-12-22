<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Integration\Infrastructure\HospitalDataRemoval;

use App\Allocation\Application\Event\HospitalDataRemovalFinished;
use App\Allocation\Application\HospitalDataRemoval\HospitalDataRemovalRefusedException;
use App\Allocation\Application\HospitalDataRemoval\HospitalDataRemover;
use App\Allocation\Application\HospitalDataRemoval\RemoveHospitalDataMessage;
use App\Allocation\Application\Service\HospitalPermissionAccess;
use App\Allocation\Domain\Entity\Allocation;
use App\Allocation\Domain\Entity\Assessment;
use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Entity\HospitalDataRemovalRun;
use App\Allocation\Domain\Enum\HospitalDataRemovalStatus;
use App\Allocation\Domain\Enum\HospitalPermission;
use App\Allocation\Infrastructure\Factory\AllocationFactory;
use App\Allocation\Infrastructure\Factory\AssessmentFactory;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalAccessGrantFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\IndicationNormalizedFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Factory\InfectionFactory;
use App\Allocation\Infrastructure\Factory\OccasionFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Allocation\Infrastructure\HospitalDataRemoval\HospitalDataRemovalOutcome;
use App\Allocation\Infrastructure\HospitalDataRemoval\HospitalDataRemovalProgress;
use App\Allocation\Infrastructure\HospitalDataRemoval\RemoveHospitalDataMessageHandler;
use App\Import\Application\HospitalDataRemoval\HospitalImportDeleter;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Shared\Application\HospitalDataRemoval\HospitalDataRemovalParticipantInterface;
use App\Shared\Application\Plugin\RemovedPluginsInterface;
use App\Shared\Infrastructure\Audit\AuditContext;
use App\Shared\Infrastructure\Audit\Entity\AuditEntry;
use App\Statistics\Application\Message\RebuildAllocationStatsProjection;
use App\Statistics\Application\MessageHandler\RebuildAllocationStatsProjectionHandler;
use App\Statistics\Infrastructure\Query\Overview\OverviewMaterializedViewsInstaller;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;

/**
 * Removal of a hospital's data (#1539, ADR 052 section 9). Two hospitals "A" and "B" in the same dispatch area, each
 * with one allocation import of one allocation; A also has a responsible person, an access grant, a confirmed upload
 * authority, an upload reminder, a notification and a KPI row. Only A's data goes; the hospital row of A stays.
 */
#[Group('materialized-view')]
final class HospitalDataRemovalTest extends DatabaseKernelTestCase
{
    use ClockSensitiveTrait;

    private Connection $connection;

    /** @var list<string> */
    private array $writtenFiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        self::mockTime(new \DateTimeImmutable('2026-12-10 12:00:00'));
        $this->connection = self::getContainer()->get(Connection::class);
        self::getContainer()->get(OverviewMaterializedViewsInstaller::class)->ensureInstalled();
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->writtenFiles);
        parent::tearDown();
    }

    public function testOnlyTheHospitalsDataGoesAndTheRemovalIsRecorded(): void
    {
        [$a, $b, $owner, $admin] = $this->twoHospitals();
        $aId = (int) $a->getId();
        $bId = (int) $b->getId();
        $sourceFile = (string) $this->importWithAllocation($a);
        // A second import of A: the removal deletes several imports in one run.
        $this->importWithAllocation($a);
        $this->importWithAllocation($b);
        HospitalAccessGrantFactory::createOne(['hospital' => $a, 'createdBy' => $admin]);
        $this->connection->insert('terms_acceptance', ['user_id' => $owner->getId(), 'hospital_id' => $aId, 'kind' => 'upload_authority', 'terms_version' => '1', 'accepted_at' => '2026-11-01 10:00:00', 'locale' => 'en', 'content_hash' => str_repeat('a', 64)]);
        $this->connection->insert('notification', ['recipient_id' => $owner->getId(), 'type' => 'import.completed', 'category' => 'import', 'priority' => 'normal', 'translation_domain' => 'import', 'title_key' => 't', 'message_key' => 'm', 'parameters' => '{}', 'action_parameters' => '{}', 'access_scope' => 'hospital', 'scope_reference_id' => $aId, 'metadata' => '{}', 'in_app_visible' => true, 'created_at' => '2026-12-01 10:00:00']);
        // A short name of A found in A's files (#2646): the count goes, the name stays.
        $this->connection->insert('hospital_short_name', ['name' => 'KH A', 'normalized_name' => 'kh a', 'hospital_id' => $aId, 'created_at' => '2026-11-01 10:00:00']);
        $this->connection->insert('hospital_short_name_sighting', ['short_name_id' => (int) $this->connection->lastInsertId(), 'hospital_id' => $aId, 'import_count' => 1, 'row_count' => 2]);
        $this->connection->insert('kpi_daily', ['date' => '2026-11-05', 'imports_count' => 1, 'successful_imports_count' => 1, 'records_total' => 1, 'records_processed' => 1, 'records_rejected' => 0, 'failed_imports_count' => 0, 'created_at' => '2026-11-05 10:00:00', 'updated_at' => '2026-11-05 10:00:00', 'hospital_id' => $aId]);
        $remover = self::getContainer()->get(HospitalDataRemover::class);

        self::assertSame(['imports' => 2, 'allocations' => 2], array_intersect_key($remover->preview($a)['imports'] ?? [], ['imports' => 1, 'allocations' => 1]));

        $run = $remover->request($a, $admin);

        foreach (['import', 'allocation', 'allocation_stats_projection', 'hospital_access_grant', 'terms_acceptance', 'kpi_daily', 'hospital_short_name_sighting'] as $table) {
            self::assertSame(0, $this->rows($table, $aId), $table.' of A');
        }
        self::assertSame(1, $this->rows('hospital_short_name', $aId), 'the short name of A stays');
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM notification WHERE scope_reference_id = :id', ['id' => $aId]));
        self::assertFileDoesNotExist($sourceFile);
        foreach (['import', 'allocation', 'allocation_stats_projection'] as $table) {
            self::assertSame(1, $this->rows($table, $bId), $table.' of B stays');
        }

        $hospital = $this->reload($aId);
        self::assertFalse($hospital->isParticipating());
        self::assertNull($hospital->getOwner());
        self::assertFalse($hospital->isDataRemovalPending());
        self::assertEquals(new \DateTimeImmutable('2026-12-10 12:00:00'), $hospital->getDataRemovedAt());

        $stored = $this->storedRun((int) $run->getId());
        self::assertSame(HospitalDataRemovalStatus::Completed, $stored->getStatus());
        self::assertNotNull($stored->getFinishedAt());
        self::assertSame($admin->getId(), $stored->getRequestedBy()?->getId());
        self::assertSame(['encounters', 'imports', 'allocation'], \array_slice(array_keys($stored->getSteps()), 0, 3), 'the steps in the order they run');
        self::assertSame(['completed'], array_values(array_unique(array_column($stored->getSteps(), 'status'))));
        self::assertSame(2, $stored->getSteps()['imports']['counts']['imports'] ?? null);

        $entry = $this->connection->fetchAssociative("SELECT actor_id, outcome, metadata FROM audit_log WHERE intent = 'hospital.data_removed' AND entity_id = :id", ['id' => (string) $aId]);
        self::assertIsArray($entry);
        self::assertSame($admin->getId(), $entry['actor_id']);
        self::assertSame(AuditEntry::OUTCOME_SUCCESS, $entry['outcome']);
        $metadata = json_decode((string) $entry['metadata'], true);
        self::assertSame(2, $metadata['intent_metadata']['steps']['imports']['imports']);
        self::assertSame(1, $metadata['intent_metadata']['steps']['allocation']['access_grants']);
        self::assertSame(1, $metadata['intent_metadata']['steps']['allocation']['short_name_sightings']);
        self::assertSame(1, $metadata['intent_metadata']['steps']['user']['upload_authorities']);
        self::assertSame(1, $metadata['intent_metadata']['steps']['notifications']['notifications']);
        self::assertSame(['recomputed_days' => 1], $metadata['intent_metadata']['steps']['kpi']);
    }

    public function testTheAuditEntriesOfTheRemovedAllocationsLoseTheirChanges(): void
    {
        [$a, $b, , $admin] = $this->twoHospitals();
        $importId = $this->importWithAllocation($a, returnId: true);
        $this->importWithAllocation($b);
        // An administrator edits A's allocation and adds an assessment: entries with clinical values.
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $allocation = $entityManager->getRepository(Allocation::class)->findOneBy(['import' => $importId]);
        self::assertInstanceOf(Allocation::class, $allocation);
        $assessment = AssessmentFactory::createOne();
        $allocation->setAge(42);
        $allocation->setAssessment($assessment);
        $entityManager->flush();
        $allocationId = (string) $allocation->getId();
        $assessmentId = (string) $allocation->getAssessment()?->getId();
        $update = $this->auditEntries(Allocation::class, $allocationId, 'update');
        self::assertCount(1, $update);
        self::assertSame(42, $this->changesOf($update[0])['age']['new'] ?? null, 'the edit is audited with its values');
        $bAllocationId = (string) $this->connection->fetchOne('SELECT id FROM allocation WHERE hospital_id = :id', ['id' => $b->getId()]);

        self::getContainer()->get(HospitalDataRemover::class)->request($a, $admin);

        $entries = [...$this->auditEntries(Allocation::class, $allocationId), ...$this->auditEntries(Assessment::class, $assessmentId)];
        self::assertSame(['create', 'update', 'create'], array_column($entries, 'action'), 'the entries stay');
        foreach ($entries as $entry) {
            self::assertSame([], $this->changesOf($entry), $entry['entity_class'].' '.$entry['action'].' has no changes');
        }
        $bEntries = $this->auditEntries(Allocation::class, $bAllocationId);
        self::assertCount(1, $bEntries);
        self::assertNotSame([], $this->changesOf($bEntries[0]), 'B\'s allocation keeps its changes');
    }

    public function testAllocationsLeftAfterTheImportsGoWithTheirAssessments(): void
    {
        [$a, $b, , $admin] = $this->twoHospitals();
        // An import of B holds two allocations of A, one with an assessment, and one of B with an assessment (as
        // fixtures can create them): deleting A's imports leaves A's allocations, the allocation step removes them.
        $bImport = ImportFactory::createOne(['hospital' => $b, 'type' => ImportType::ALLOCATION, 'status' => ImportStatus::COMPLETED]);
        $aAssessmentId = (string) $this->allocationIn($bImport, $a, AssessmentFactory::createOne())->getAssessment()?->getId();
        $this->allocationIn($bImport, $a, null);
        $bAssessmentId = (string) $this->allocationIn($bImport, $b, AssessmentFactory::createOne())->getAssessment()?->getId();
        self::assertNotSame([], $this->changesOf($this->auditEntries(Assessment::class, $aAssessmentId, 'create')[0]), 'the assessment is audited with its values');

        $run = self::getContainer()->get(HospitalDataRemover::class)->request($a, $admin);

        self::assertSame(0, $this->rows('allocation', (int) $a->getId()));
        self::assertSame(['allocations' => 2, 'assessments' => 1], array_intersect_key($this->storedRun((int) $run->getId())->getSteps()['allocation']['counts'] ?? [], ['allocations' => 1, 'assessments' => 1]));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM assessment WHERE id = :id', ['id' => $aAssessmentId]), 'A\'s assessment is gone');
        $aEntries = $this->auditEntries(Assessment::class, $aAssessmentId);
        self::assertSame(['create'], array_column($aEntries, 'action'), 'the entry stays');
        self::assertSame([], $this->changesOf($aEntries[0]), 'without its changes');

        self::assertSame(1, $this->rows('allocation', (int) $b->getId()));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM assessment WHERE id = :id', ['id' => $bAssessmentId]), 'B\'s assessment stays');
        self::assertNotSame([], $this->changesOf($this->auditEntries(Assessment::class, $bAssessmentId, 'create')[0]), 'B\'s assessment keeps its changes');
    }

    public function testUploadsAreRefusedWhileTheRemovalRuns(): void
    {
        [$a, $b, , $admin] = $this->twoHospitals();
        $a->requestDataRemoval(new \DateTimeImmutable('2026-12-10 12:00:00'));
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $uploadable = self::getContainer()->get(HospitalPermissionAccess::class)->resolveHospitalIdsWithPermission($admin, HospitalPermission::Import);

        self::assertNotContains($a->getId(), $uploadable);
        self::assertContains($b->getId(), $uploadable);
    }

    public function testARunningImportMakesTheJobWaitAndARetrySkipsTheFinishedSteps(): void
    {
        [$a, , , $admin] = $this->twoHospitals();
        $importId = $this->importWithAllocation($a, ImportStatus::RUNNING, returnId: true);
        $run = $this->pendingRun($a, $admin);
        $message = new RemoveHospitalDataMessage((int) $a->getId(), (int) $run->getId(), $admin->getId());
        $handler = self::getContainer()->get(RemoveHospitalDataMessageHandler::class);

        try {
            $handler($message);
            self::fail('A running import must make the job wait.');
        } catch (RecoverableMessageHandlingException) {
        }

        self::assertSame(1, $this->rows('import', (int) $a->getId()));
        self::assertTrue($this->reload((int) $a->getId())->isDataRemovalPending());
        $waiting = $this->storedRun((int) $run->getId());
        self::assertSame(HospitalDataRemovalStatus::Waiting, $waiting->getStatus());
        self::assertSame('completed', $waiting->getSteps()['encounters']['status'], 'the encounter step finished before');
        self::assertSame('waiting', $waiting->getSteps()['imports']['status']);
        self::assertSame('pending', $waiting->getSteps()['kpi']['status']);
        self::assertSame(0, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM audit_log WHERE intent = 'hospital.data_removed'"));

        // The import ends; the retry finishes the removal.
        $this->connection->update('import', ['status' => ImportStatus::FAILED->value], ['id' => $importId]);
        $handler($message);

        $finished = $this->storedRun((int) $run->getId());
        self::assertSame(HospitalDataRemovalStatus::Completed, $finished->getStatus());
        self::assertSame(1, $finished->getSteps()['imports']['counts']['imports'] ?? null);
        self::assertSame(0, $this->rows('import', (int) $a->getId()));
    }

    public function testASecondRequestWhileItRunsIsRefused(): void
    {
        [$a, , , $admin] = $this->twoHospitals();
        $this->pendingRun($a, $admin);

        $this->expectException(HospitalDataRemovalRefusedException::class);

        self::getContainer()->get(HospitalDataRemover::class)->request($a, $admin);
    }

    public function testARemovedPluginWithDataRefusesTheRequestAndChangesNothing(): void
    {
        [$a, , , $admin] = $this->twoHospitals();
        $this->connection->insert('doctrine_migration_versions', ['version' => 'Cois\\Plugin\\Gone\\Migrations\\Version20261201000000', 'executed_at' => '2026-12-01 10:00:00', 'execution_time' => 1]);

        try {
            self::getContainer()->get(HospitalDataRemover::class)->request($a, $admin);
            self::fail('The request must be refused while a plugin is removed.');
        } catch (HospitalDataRemovalRefusedException $refused) {
            self::assertSame(HospitalDataRemovalRefusedException::PLUGIN_REMOVED, $refused->reason);
        }

        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM hospital_data_removal_run WHERE hospital_id = :id', ['id' => $a->getId()]));
        self::assertFalse($this->reload((int) $a->getId())->isDataRemovalPending());
    }

    public function testARemovalThatStartedMeanwhileRefusesTheRequest(): void
    {
        [$a, , , $admin] = $this->twoHospitals();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $hospital = $entityManager->find(Hospital::class, $a->getId());
        self::assertInstanceOf(Hospital::class, $hospital);
        self::assertFalse($hospital->isDataRemovalPending());
        // A parallel request committed after this one loaded the hospital (#2690).
        $this->connection->update('hospital', ['data_removal_requested_at' => '2026-12-10 11:59:00'], ['id' => $hospital->getId()]);
        $bus = new class implements MessageBusInterface {
            /** @var list<object> */
            public array $dispatched = [];

            public function dispatch(object $message, array $stamps = []): Envelope
            {
                $this->dispatched[] = $message;

                return Envelope::wrap($message, $stamps);
            }
        };
        $container = self::getContainer();
        $remover = new HospitalDataRemover($entityManager, $container->get(AuditContext::class), $bus, $container->get(ClockInterface::class), [], $container->get(RemovedPluginsInterface::class));

        try {
            $remover->request($hospital, $admin);
            self::fail('The second request must be refused.');
        } catch (HospitalDataRemovalRefusedException) {
        }

        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM hospital_data_removal_run WHERE hospital_id = :id', ['id' => $hospital->getId()]));
        self::assertSame([], $bus->dispatched, 'no removal message');
        self::assertTrue($entityManager->isOpen(), 'the refusal leaves the entity manager open');
    }

    public function testAFailedStepFailsTheRunOnlyOnceNoRetryFollows(): void
    {
        [$a, , , $admin] = $this->twoHospitals();
        $run = $this->pendingRun($a, $admin);
        $message = new RemoveHospitalDataMessage((int) $a->getId(), (int) $run->getId(), $admin->getId());
        $handler = $this->handlerWith($this->participantFailing(times: 1));

        try {
            $handler($message);
            self::fail('The failure must reach the job.');
        } catch (\RuntimeException $exception) {
            self::assertSame('Disk full.', $exception->getMessage());
        }

        $open = $this->storedRun((int) $run->getId());
        self::assertSame(HospitalDataRemovalStatus::Running, $open->getStatus(), 'a retry may follow');
        self::assertSame('failed', $open->getSteps()['imports']['status']);
        self::assertNull($open->getFinishedAt());
        self::assertSame(0, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM audit_log WHERE intent = 'hospital.data_removed'"));
        self::assertSame(0, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM notification WHERE type = 'hospital_data_removal.finished'"));

        // The third retry fails too; Messenger gives up on the job.
        self::getContainer()->get(EventDispatcherInterface::class)->dispatch(new WorkerMessageFailedEvent(new Envelope($message, [new RedeliveryStamp(3)]), 'async_priority_low', $exception));

        $failed = $this->storedRun((int) $run->getId());
        self::assertSame(HospitalDataRemovalStatus::Failed, $failed->getStatus());
        self::assertSame('failed', $failed->getSteps()['imports']['status']);
        self::assertEquals(new \DateTimeImmutable('2026-12-10 12:00:00'), $failed->getFinishedAt());
        self::assertTrue($this->reload((int) $a->getId())->isDataRemovalPending(), 'the hospital stays blocked until the removal succeeds');
        $metadata = json_decode((string) $this->connection->fetchOne("SELECT metadata FROM audit_log WHERE intent = 'hospital.data_removed'"), true);
        self::assertSame(['routine_version' => 2, 'outcome' => 'failed', 'failed_step' => 'imports'], $metadata['intent_metadata']);
        self::assertSame(
            [['recipient_id' => $admin->getId(), 'parameters' => '{"hospitalName":"'.$a->getName().'","outcome":"failed"}']],
            $this->connection->fetchAllAssociative("SELECT recipient_id, parameters FROM notification WHERE type = 'hospital_data_removal.finished'"),
            'the person who started it is told that it failed',
        );
    }

    public function testARetryAfterAFailedStepRecordsOnlyTheSuccess(): void
    {
        [$a, , , $admin] = $this->twoHospitals();
        $run = $this->pendingRun($a, $admin);
        $message = new RemoveHospitalDataMessage((int) $a->getId(), (int) $run->getId(), $admin->getId());
        $handler = $this->handlerWith($this->participantFailing(times: 1));
        $finished = [];
        self::getContainer()->get(EventDispatcherInterface::class)->addListener(HospitalDataRemovalFinished::class, static function (HospitalDataRemovalFinished $event) use (&$finished): void {
            $finished[] = $event->succeeded;
        });

        try {
            $handler($message);
            self::fail('The first attempt must fail.');
        } catch (\RuntimeException) {
        }
        $handler($message);

        $stored = $this->storedRun((int) $run->getId());
        self::assertSame(HospitalDataRemovalStatus::Completed, $stored->getStatus());
        self::assertSame(['status' => 'completed', 'counts' => ['imports' => 1]], $stored->getSteps()['imports']);
        self::assertSame([true], $finished, 'one finished event, for the success');
        self::assertSame(
            [['outcome' => 'success']],
            $this->connection->fetchAllAssociative("SELECT outcome FROM audit_log WHERE intent = 'hospital.data_removed'"),
        );
        self::assertFalse($this->reload((int) $a->getId())->isDataRemovalPending());
    }

    public function testAMessageForAHospitalWithoutPendingRemovalChangesNothing(): void
    {
        [$a, , , $admin] = $this->twoHospitals();
        $this->importWithAllocation($a);

        self::getContainer()->get(RemoveHospitalDataMessageHandler::class)(new RemoveHospitalDataMessage((int) $a->getId(), 999, $admin->getId()));

        self::assertSame(1, $this->rows('import', (int) $a->getId()));
        self::assertNotNull($this->reload((int) $a->getId())->getOwner());
    }

    public function testAnImportThatIsGoneIsSkipped(): void
    {
        [$a] = $this->twoHospitals();

        self::assertSame(0, self::getContainer()->get(HospitalImportDeleter::class)->delete((int) $a->getId(), [999999]));
    }

    /** The `imports` step only: fails the first `$times` attempts with "Disk full.", then removes one import. */
    private function participantFailing(int $times): HospitalDataRemovalParticipantInterface
    {
        return new class($times) implements HospitalDataRemovalParticipantInterface {
            public function __construct(private int $failuresLeft)
            {
            }

            public function key(): string
            {
                return 'imports';
            }

            public function countForHospital(int $hospitalId): array
            {
                return [];
            }

            public function removeForHospital(int $hospitalId): array
            {
                if ($this->failuresLeft > 0) {
                    --$this->failuresLeft;

                    throw new \RuntimeException('Disk full.');
                }

                return ['imports' => 1];
            }
        };
    }

    private function handlerWith(HospitalDataRemovalParticipantInterface $participant): RemoveHospitalDataMessageHandler
    {
        $container = self::getContainer();

        return new RemoveHospitalDataMessageHandler(
            $container->get(EntityManagerInterface::class),
            $container->get(HospitalDataRemovalProgress::class),
            $container->get(HospitalDataRemovalOutcome::class),
            [$participant],
        );
    }

    /**
     * @return array{Hospital, Hospital, User, User}
     */
    private function twoHospitals(): array
    {
        $admin = UserFactory::new()->asAdmin()->create(['username' => 'admin']);
        $owner = UserFactory::createOne(['username' => 'owner']);
        $state = StateFactory::createOne(['createdBy' => $admin]);
        $area = DispatchAreaFactory::createOne(['state' => $state, 'createdBy' => $admin]);
        foreach ([SpecialityFactory::class, DepartmentFactory::class, AssignmentFactory::class, OccasionFactory::class, InfectionFactory::class, IndicationRawFactory::class, IndicationNormalizedFactory::class] as $factory) {
            $factory::createOne(['createdBy' => $admin]);
        }
        $a = HospitalFactory::createOne(['name' => 'Hospital A', 'owner' => $owner, 'state' => $state, 'dispatchArea' => $area, 'createdBy' => $admin, 'isParticipating' => true]);
        $b = HospitalFactory::createOne(['name' => 'Hospital B', 'owner' => $admin, 'state' => $state, 'dispatchArea' => $area, 'createdBy' => $admin, 'isParticipating' => true]);

        return [$a, $b, $owner, $admin];
    }

    /**
     * @return ($returnId is true ? int : string) the import's id, or the absolute path of its source file
     */
    private function importWithAllocation(Hospital $hospital, ImportStatus $status = ImportStatus::COMPLETED, bool $returnId = false): int|string
    {
        $projectDir = (string) self::getContainer()->getParameter('kernel.project_dir');
        $absolutePath = Path::join((string) self::getContainer()->getParameter('app.imports_base_dir'), '_tests', getenv('TEST_TOKEN') ?: '0', bin2hex(random_bytes(6)).'.csv');
        new Filesystem()->dumpFile($absolutePath, "header1;header2\nvalue1;value2\n");
        $this->writtenFiles[] = $absolutePath;

        $import = ImportFactory::createOne([
            'hospital' => $hospital,
            'type' => ImportType::ALLOCATION,
            'status' => $status,
            'filePath' => ltrim(Path::makeRelative($absolutePath, $projectDir), '/'),
            'fileExtension' => 'csv',
            'fileMimeType' => 'text/csv',
            'fileSize' => (int) filesize($absolutePath),
            'rowCount' => 1,
            'rowsPassed' => 1,
            'rowsRejected' => 0,
            'runCount' => 1,
            'runTime' => 50,
        ]);
        // A fixed age, so that the audited edit to 42 always changes it (#2587).
        AllocationFactory::createOne(['import' => $import, 'hospital' => $hospital, 'age' => 30, 'dispatchArea' => $hospital->getDispatchArea(), 'state' => $hospital->getState(), 'indicationRaw' => IndicationRawFactory::random(), 'indicationNormalized' => IndicationNormalizedFactory::random()]);
        self::getContainer()->get(RebuildAllocationStatsProjectionHandler::class)(new RebuildAllocationStatsProjection((int) $import->getId()));

        return $returnId ? (int) $import->getId() : $absolutePath;
    }

    private function allocationIn(Import $import, Hospital $hospital, ?Assessment $assessment): Allocation
    {
        return AllocationFactory::createOne(['import' => $import, 'assessment' => $assessment, 'hospital' => $hospital, 'dispatchArea' => $hospital->getDispatchArea(), 'state' => $hospital->getState(), 'indicationRaw' => IndicationRawFactory::random(), 'indicationNormalized' => IndicationNormalizedFactory::random()]);
    }

    /** A requested removal whose message is not handled yet. */
    private function pendingRun(Hospital $hospital, User $requestedBy): HospitalDataRemovalRun
    {
        $hospital->requestDataRemoval(new \DateTimeImmutable('2026-12-10 12:00:00'));
        $run = new HospitalDataRemovalRun($hospital, $requestedBy, self::getContainer()->get(HospitalDataRemover::class)->stepKeys(), new \DateTimeImmutable('2026-12-10 12:00:00'));
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($run);
        $entityManager->flush();

        return $run;
    }

    private function storedRun(int $runId): HospitalDataRemovalRun
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        $run = $entityManager->find(HospitalDataRemovalRun::class, $runId);
        self::assertInstanceOf(HospitalDataRemovalRun::class, $run);

        return $run;
    }

    /**
     * @return list<array{entity_class: string, action: string, actor_id: ?int, changes: string}>
     */
    private function auditEntries(string $entityClass, string $entityId, ?string $action = null): array
    {
        /** @var list<array{entity_class: string, action: string, actor_id: ?int, changes: string}> $entries */
        $entries = $this->connection->fetchAllAssociative(
            'SELECT entity_class, action, actor_id, changes FROM audit_log WHERE entity_class = :class AND entity_id = :id AND (CAST(:action AS VARCHAR) IS NULL OR action = :action) ORDER BY id',
            ['class' => $entityClass, 'id' => $entityId, 'action' => $action],
        );

        return $entries;
    }

    /**
     * @param array{changes: string} $entry
     *
     * @return array<string, mixed>
     */
    private function changesOf(array $entry): array
    {
        $changes = json_decode($entry['changes'], true);
        self::assertIsArray($changes);

        return $changes;
    }

    private function rows(string $table, int $hospitalId): int
    {
        return (int) $this->connection->fetchOne(\sprintf('SELECT COUNT(*) FROM %s WHERE hospital_id = :id', $table), ['id' => $hospitalId]);
    }

    private function reload(int $hospitalId): Hospital
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        $hospital = $entityManager->find(Hospital::class, $hospitalId);
        self::assertInstanceOf(Hospital::class, $hospital);

        return $hospital;
    }
}
