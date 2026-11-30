<?php

declare(strict_types=1);

namespace App\Tests\Import\Integration\MessageHandler;

use App\Allocation\Domain\Entity\ClosureInterval;
use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Application\DTO\ImportRunContext;
use App\Import\Application\Event\ImportCompleted;
use App\Import\Application\Event\ImportFailed;
use App\Import\Application\Mapping\ClosureHospitalGuard;
use App\Import\Application\Message\ImportClosuresMessage;
use App\Import\Application\MessageHandler\ImportClosuresMessageHandler;
use App\Import\Application\Service\ImportRunLifecycle;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportRunReasonCode;
use App\Import\Domain\Enum\ImportRunStatus;
use App\Import\Domain\Enum\ImportRunTrigger;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use App\Import\Infrastructure\Repository\ImportRepository;
use App\Import\Infrastructure\Repository\ImportRunRepository;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Uid\Uuid;

final class ImportClosuresMessageHandlerTest extends DatabaseKernelTestCase
{
    private EntityManagerInterface $em;
    private ImportRepository $imports;
    private ImportClosuresMessageHandler $handler;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->em = $container->get(EntityManagerInterface::class);
        $this->imports = $container->get(ImportRepository::class);
        $this->handler = $container->get(ImportClosuresMessageHandler::class);
    }

    public function testUnknownImportIdDoesNotThrow(): void
    {
        $this->expectNotToPerformAssertions();

        $this->handler->__invoke(new ImportClosuresMessage(2_147_483_647));
    }

    public function testSuccessfulRunStoresIntervalsAndASecondRunCleansThePreviousOnes(): void
    {
        ['id' => $id] = $this->arrangeRunnableImport();
        $completed = [];
        $failed = [];
        $this->listen($completed, $failed);

        $this->handler->__invoke(new ImportClosuresMessage($id));

        self::assertSame([$id], $completed);
        self::assertSame([], $failed);
        $fresh = $this->imports->find($id);
        self::assertInstanceOf(Import::class, $fresh);
        self::assertSame(ImportStatus::COMPLETED, $fresh->getStatus());
        self::assertSame(1, $fresh->getRowCount());
        self::assertSame(1, $fresh->getRowsPassed());
        self::assertCount(1, $this->em->getRepository(ClosureInterval::class)->findBy(['import' => $id]));
        $coverage = $fresh->getDataCoverage();
        self::assertNotNull($coverage, 'Coverage is stored when the run finishes.');
        self::assertSame(1, $coverage->records);
        self::assertFalse($coverage->isEmpty());

        $completedAgain = [];
        $failedAgain = [];
        $this->listen($completedAgain, $failedAgain);
        $this->handler->__invoke(new ImportClosuresMessage($id));

        self::assertSame([$id], $completedAgain);
        self::assertSame([], $failedAgain);
        self::assertCount(1, $this->em->getRepository(ClosureInterval::class)->findBy(['import' => $id]));
    }

    public function testRunMessageCompletesItsRunAndARedeliveryIsIgnored(): void
    {
        ['id' => $id] = $this->arrangeRunnableImport();
        $lifecycle = self::getContainer()->get(ImportRunLifecycle::class);
        $run = $lifecycle->register($id, ImportRunTrigger::Console);
        $message = new ImportClosuresMessage($id, $run->getId()->toRfc4122());
        $completed = [];
        $failed = [];
        $this->listen($completed, $failed);

        $this->handler->__invoke($message);
        $this->handler->__invoke($message);

        self::assertSame([$id], $completed, 'A redelivered message of a finished run is acknowledged without processing.');
        self::assertSame([], $failed);
        $this->em->clear();
        $storedRun = self::getContainer()->get(ImportRunRepository::class)->find($run->getId());
        self::assertSame(ImportRunStatus::Completed, $storedRun?->getStatus());
        self::assertSame(1, $storedRun?->getRowsTotal());
        self::assertSame(1, $this->imports->find($id)?->getRunCount());
    }

    public function testMessageOfASupersededRunIsAcknowledgedWithoutProcessing(): void
    {
        ['id' => $id] = $this->arrangeRunnableImport();
        $lifecycle = self::getContainer()->get(ImportRunLifecycle::class);
        $old = $lifecycle->register($id, ImportRunTrigger::Console);
        $lifecycle->register($id, ImportRunTrigger::Console);
        $completed = [];
        $failed = [];
        $this->listen($completed, $failed);

        $this->handler->__invoke(new ImportClosuresMessage($id, $old->getId()->toRfc4122()));

        self::assertSame([], $completed);
        self::assertSame([], $failed);
        self::assertSame(ImportStatus::PENDING, $this->imports->find($id)?->getStatus());
        self::assertCount(0, $this->em->getRepository(ClosureInterval::class)->findBy(['import' => $id]));
    }

    public function testACompletedRunIsRecordedInJobRunWithTheCountersOfTheImport(): void
    {
        ['id' => $id] = $this->arrangeRunnableImport();
        $run = self::getContainer()->get(ImportRunLifecycle::class)->register($id, ImportRunTrigger::Console);

        $this->handler->__invoke(new ImportClosuresMessage($id, $run->getId()->toRfc4122()));

        $connection = self::getContainer()->get(Connection::class);
        $jobRun = $connection->fetchAssociative("SELECT * FROM job_run WHERE job = 'closure_import' AND import_id = ?", [$id]);
        self::assertIsArray($jobRun);
        self::assertSame('closure_import', $jobRun['job']);
        self::assertSame('completed', $jobRun['status']);
        self::assertSame($run->getId()->toRfc4122(), $jobRun['import_run_id']);
        $metrics = json_decode((string) $jobRun['metrics'], true);
        self::assertIsArray($metrics);
        self::assertSame(1, $metrics['rows_total']);
        self::assertSame(1, $metrics['rows_ok']);
        self::assertSame(0, $metrics['rows_rejected']);
        self::assertArrayNotHasKey('rows_deduplicated', $metrics, 'Closure imports have no deduplication.');
        self::assertGreaterThanOrEqual(1, $metrics['chunks']);
    }

    public function testRunWithMissingCsvEndsAsFailedWithReasonCode(): void
    {
        $owner = $this->betaOwner();
        $hospital = $this->hospitalOwnedBy($owner);
        $id = $this->persistImport(
            $owner,
            $hospital,
            ImportType::CLOSURE,
            'var/imports/'.date('Y/m').'/closure-missing-'.bin2hex(random_bytes(6)).'.csv',
        );
        $run = self::getContainer()->get(ImportRunLifecycle::class)->register($id, ImportRunTrigger::Console);

        $this->handler->__invoke(new ImportClosuresMessage($id, $run->getId()->toRfc4122()));

        $this->em->clear();
        $storedRun = self::getContainer()->get(ImportRunRepository::class)->find($run->getId());
        self::assertSame(ImportRunStatus::Failed, $storedRun?->getStatus());
        self::assertSame(ImportRunReasonCode::FileNotFound, $storedRun?->getReasonCode());
        self::assertSame(ImportStatus::FAILED, $this->imports->find($id)?->getStatus());
    }

    public function testSecondRunCleansTheFirstRunsIntervals(): void
    {
        ['id' => $id] = $this->arrangeRunnableImport();
        $lifecycle = self::getContainer()->get(ImportRunLifecycle::class);

        foreach ([1, 2] as $_) {
            $run = $lifecycle->register($id, ImportRunTrigger::Console);
            $this->handler->__invoke(new ImportClosuresMessage($id, $run->getId()->toRfc4122()));
        }

        $this->em->clear();
        self::assertCount(1, $this->em->getRepository(ClosureInterval::class)->findBy(['import' => $id]));
        self::assertSame(2, $this->imports->find($id)?->getRunCount());
    }

    public function testUnreadableFileAfterAnEarlierRunEndsTheRunWithAProcessingError(): void
    {
        ['id' => $id, 'path' => $path] = $this->arrangeRunnableImport();
        $lifecycle = self::getContainer()->get(ImportRunLifecycle::class);
        $first = $lifecycle->register($id, ImportRunTrigger::Console);
        $this->handler->__invoke(new ImportClosuresMessage($id, $first->getId()->toRfc4122()));
        \file_put_contents($path, '');

        $second = $lifecycle->register($id, ImportRunTrigger::Console);
        $this->handler->__invoke(new ImportClosuresMessage($id, $second->getId()->toRfc4122()));

        $this->em->clear();
        $stored = self::getContainer()->get(ImportRunRepository::class)->find($second->getId());
        self::assertSame(ImportRunStatus::Failed, $stored?->getStatus());
        self::assertSame(ImportRunReasonCode::ProcessingError, $stored?->getReasonCode());
        self::assertCount(0, $this->em->getRepository(ClosureInterval::class)->findBy(['import' => $id]), 'The earlier run\'s intervals were cleaned up.');
    }

    public function testAFileWithoutRequiredColumnsEndsAsFormatUnsupportedAndKeepsTheEarlierIntervals(): void
    {
        ['id' => $id, 'path' => $path] = $this->arrangeRunnableImport();
        $lifecycle = self::getContainer()->get(ImportRunLifecycle::class);
        $first = $lifecycle->register($id, ImportRunTrigger::Console);
        $this->handler->__invoke(new ImportClosuresMessage($id, $first->getId()->toRfc4122()));
        // #1005: a file of another layout (two columns only) on a reprocess.
        \file_put_contents($path, "\"Spalte A\";\"Spalte B\"\n\"1\";\"2\"\n");

        $second = $lifecycle->register($id, ImportRunTrigger::Console);
        $this->handler->__invoke(new ImportClosuresMessage($id, $second->getId()->toRfc4122()));

        $this->em->clear();
        $stored = self::getContainer()->get(ImportRunRepository::class)->find($second->getId());
        self::assertSame(ImportRunStatus::Failed, $stored?->getStatus());
        self::assertSame(ImportRunReasonCode::FormatUnsupported, $stored?->getReasonCode());
        self::assertCount(1, $this->em->getRepository(ClosureInterval::class)->findBy(['import' => $id]), 'The earlier run\'s intervals stay.');
    }

    public function testRunAboveTheRejectionLimitDiscardsItsIntervalsAndKeepsTheRejects(): void
    {
        ['id' => $id, 'path' => $path] = $this->arrangeRunnableImport();
        // 1 valid + 1 rejected row (unknown department): 50 % rejected.
        \file_put_contents($path, "Closure Handler Hospital;Innere Medizin;Unbekannt;Notfallversorgung;02.01.2026;08:00:00;30;02.01.2026;08:30:00;Überlastung der Notaufnahme;02.01.2026 08:05:00;02.01.2026 08:05:00;Klinik\n", \FILE_APPEND);
        $run = self::getContainer()->get(ImportRunLifecycle::class)->register($id, ImportRunTrigger::Console);

        $this->handler->__invoke(new ImportClosuresMessage($id, $run->getId()->toRfc4122()));

        $this->em->clear();
        $import = $this->imports->find($id);
        self::assertInstanceOf(Import::class, $import);
        self::assertSame(ImportStatus::FAILED, $import->getStatus());
        self::assertSame(2, $import->getRowCount());
        self::assertSame(1, $import->getRowsRejected());
        self::assertCount(0, $this->em->getRepository(ClosureInterval::class)->findBy(['import' => $id]));
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM import_reject WHERE import_id = ?', [$id]));
    }

    public function testRetryableErrorIsRethrownAndLeavesTheRunOpen(): void
    {
        ['id' => $id] = $this->arrangeRunnableImport();
        $lifecycle = self::getContainer()->get(ImportRunLifecycle::class);
        $run = $lifecycle->register($id, ImportRunTrigger::Console);
        $context = $lifecycle->start(new ImportClosuresMessage($id, $run->getId()->toRfc4122()));
        self::assertInstanceOf(ImportRunContext::class, $context);
        $deadlock = new DeadlockException(new class('deadlock detected') extends AbstractException {
        }, null);

        try {
            new \ReflectionMethod(ImportClosuresMessageHandler::class, 'handleRunError')
                ->invoke($this->handler, $context, $deadlock, 10);
            self::fail('A retryable error must be rethrown.');
        } catch (DeadlockException $e) {
            self::assertSame($deadlock, $e);
        }

        $this->em->clear();
        self::assertSame(ImportRunStatus::Running, self::getContainer()->get(ImportRunRepository::class)->find($run->getId())?->getStatus());
    }

    public function testRunOfAMissingImportIsIgnored(): void
    {
        $this->expectNotToPerformAssertions();

        new \ReflectionMethod(ImportClosuresMessageHandler::class, 'processRun')
            ->invoke($this->handler, new ImportRunContext(2_147_483_647, Uuid::v7()));
    }

    public function testRunThatIsSupersededBeforeItsFirstCommitWritesNothing(): void
    {
        ['id' => $id] = $this->arrangeRunnableImport();
        $lifecycle = self::getContainer()->get(ImportRunLifecycle::class);
        $runA = $lifecycle->register($id, ImportRunTrigger::Console);
        $contextA = $lifecycle->start(new ImportClosuresMessage($id, $runA->getId()->toRfc4122()));
        self::assertInstanceOf(ImportRunContext::class, $contextA);
        $lifecycle->register($id, ImportRunTrigger::Console);

        new \ReflectionMethod(ImportClosuresMessageHandler::class, 'processRun')
            ->invoke($this->handler, $contextA);

        $this->em->clear();
        self::assertSame(ImportStatus::PENDING, $this->imports->find($id)?->getStatus());
        self::assertCount(0, $this->em->getRepository(ClosureInterval::class)->findBy(['import' => $id]));
    }

    public function testImportWithoutFilePathCannotStart(): void
    {
        ['id' => $id] = $this->arrangeRunnableImport();
        $import = $this->imports->find($id);
        self::assertNotNull($import);
        new \ReflectionProperty($import, 'filePath')->setValue($import, null);

        $reason = new \ReflectionMethod(ImportClosuresMessageHandler::class, 'resolveSourceFile')
            ->invoke($this->handler, $import);

        self::assertSame(ImportRunReasonCode::MissingFilePath, $reason);
        $this->em->clear();
    }

    public function testMissingCsvMarksTheImportFailed(): void
    {
        $owner = $this->betaOwner();
        $hospital = $this->hospitalOwnedBy($owner);
        $id = $this->persistImport(
            $owner,
            $hospital,
            ImportType::CLOSURE,
            'var/imports/'.date('Y/m').'/closure-missing-'.bin2hex(random_bytes(6)).'.csv',
        );
        $completed = [];
        $failed = [];
        $this->listen($completed, $failed);

        $this->handler->__invoke(new ImportClosuresMessage($id));

        self::assertSame([$id], $failed);
        self::assertSame([], $completed);
        self::assertSame(ImportStatus::FAILED, $this->imports->find($id)?->getStatus());
    }

    public function testEmptyCsvFailsBeforeTheRunStarts(): void
    {
        $owner = $this->betaOwner();
        $hospital = $this->hospitalOwnedBy($owner);
        $importsBaseDir = (string) self::getContainer()->getParameter('app.imports_base_dir');
        $projectDir = (string) self::getContainer()->getParameter('kernel.project_dir');
        $targetDir = $importsBaseDir.'/_tests/closure-handler/'.bin2hex(random_bytes(4));
        if (!is_dir($targetDir) && !mkdir($targetDir, 0775, true) && !is_dir($targetDir)) {
            self::fail('Unable to create imports test directory: '.$targetDir);
        }
        $absolutePath = $targetDir.'/empty.csv';
        self::assertNotFalse(file_put_contents($absolutePath, ''));
        $storedPath = ltrim(str_replace('\\', '/', (string) preg_replace(
            '#^'.preg_quote($projectDir, '#').'/?#',
            '',
            $absolutePath,
        )), '/');
        $id = $this->persistImport($owner, $hospital, ImportType::CLOSURE, $storedPath);
        $completed = [];
        $failed = [];
        $this->listen($completed, $failed);

        $this->handler->__invoke(new ImportClosuresMessage($id));

        self::assertSame([$id], $failed);
        self::assertSame([], $completed);
        self::assertSame(ImportStatus::FAILED, $this->imports->find($id)?->getStatus());
    }

    public function testPathOutsideTheImportDirectoryMarksTheImportFailed(): void
    {
        $owner = $this->betaOwner();
        $hospital = $this->hospitalOwnedBy($owner);
        $id = $this->persistImport($owner, $hospital, ImportType::CLOSURE, '/etc/passwd');
        $completed = [];
        $failed = [];
        $this->listen($completed, $failed);

        $this->handler->__invoke(new ImportClosuresMessage($id));

        self::assertSame([$id], $failed);
        self::assertSame(ImportStatus::FAILED, $this->imports->find($id)?->getStatus());
    }

    public function testWrongImportTypeMarksTheImportFailed(): void
    {
        $owner = $this->betaOwner();
        $hospital = $this->hospitalOwnedBy($owner);
        $id = $this->persistImport($owner, $hospital, ImportType::ALLOCATION, 'var/imports/unused.csv');

        $this->handler->__invoke(new ImportClosuresMessage($id));

        self::assertSame(ImportStatus::FAILED, $this->imports->find($id)?->getStatus());
    }

    public function testCreatorWithoutBetaRoleMarksTheImportFailed(): void
    {
        $owner = UserFactory::createOne(['username' => 'closure-no-beta-'.bin2hex(random_bytes(3)), 'roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $hospital = $this->hospitalOwnedBy($owner);
        $id = $this->persistImport($owner, $hospital, ImportType::CLOSURE, 'var/imports/unused.csv');

        $this->handler->__invoke(new ImportClosuresMessage($id));

        self::assertSame(ImportStatus::FAILED, $this->imports->find($id)?->getStatus());
    }

    public function testCreatorWithoutImportPermissionMarksTheImportFailed(): void
    {
        $owner = $this->betaOwner();
        $stranger = $this->betaOwner();
        $hospital = $this->hospitalOwnedBy($owner);
        $id = $this->persistImport($stranger, $hospital, ImportType::CLOSURE, 'var/imports/unused.csv');

        $this->handler->__invoke(new ImportClosuresMessage($id));

        self::assertSame(ImportStatus::FAILED, $this->imports->find($id)?->getStatus());
    }

    public function testRunFailureMarksTheImportFailedAndRethrows(): void
    {
        $owner = $this->betaOwner();
        $hospital = $this->hospitalOwnedBy($owner);
        $import = $this->em->find(Import::class, $this->persistImport($owner, $hospital, ImportType::CLOSURE, 'var/imports/unused.csv'));
        self::assertInstanceOf(Import::class, $import);

        $reader = new class implements \App\Import\Application\Contracts\RowReaderInterface {
            public function rows(): iterable
            {
                return [];
            }

            public function header(): ?array
            {
                return null;
            }

            public function rowsAssoc(): iterable
            {
                throw new \RuntimeException('closure row reader failed');
            }
        };
        $writer = $this->createStub(\App\Import\Application\Contracts\RejectWriterInterface::class);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('closure row reader failed');

        try {
            $this->handler->run(
                $import,
                $reader,
                $writer,
                new ClosureHospitalGuard()->profile(
                    (int) $hospital->getId(),
                    [(int) $hospital->getId() => (string) $hospital->getName()],
                    [],
                ),
            );
        } finally {
            self::assertSame(ImportStatus::FAILED, $this->imports->find($import->getId())?->getStatus());
        }
    }

    public function testPermissionReasonsForMissingCreatorAndHospital(): void
    {
        $method = new \ReflectionMethod(ImportClosuresMessageHandler::class, 'resolvePermissionFailure');

        $withoutCreator = new Import()->setType(ImportType::CLOSURE);
        self::assertSame(ImportRunReasonCode::MissingCreator, $method->invoke($this->handler, $withoutCreator));

        $creator = $this->betaOwner();
        $withoutHospital = new Import()
            ->setType(ImportType::CLOSURE)
            ->setCreatedBy($this->em->getReference(User::class, $creator->getId()));
        self::assertSame(ImportRunReasonCode::MissingHospital, $method->invoke($this->handler, $withoutHospital));
    }

    /**
     * @param list<int> $completed
     * @param list<int> $failed
     */
    private function listen(array &$completed, array &$failed): void
    {
        $dispatcher = self::getContainer()->get(EventDispatcherInterface::class);
        $dispatcher->addListener(ImportCompleted::class, function (object $event) use (&$completed): void {
            if ($event instanceof ImportCompleted) {
                $completed[] = $event->importId;
            }
        });
        $dispatcher->addListener(ImportFailed::class, function (object $event) use (&$failed): void {
            if ($event instanceof ImportFailed) {
                $failed[] = $event->importId;
            }
        });
    }

    /**
     * @return array{id: int, path: string}
     */
    private function arrangeRunnableImport(): array
    {
        $owner = $this->betaOwner();
        $hospital = $this->hospitalOwnedBy($owner, 'Closure Handler Hospital');
        SpecialityFactory::createOne(['name' => 'Innere Medizin']);
        DepartmentFactory::createOne(['name' => 'Kardiologie']);

        $csv = "Krankenhaus-Kurzname;Fachgebiet;Fachbereich;Behandlungsdringlichkeit;Datum (Schließungs-Beginn);Uhrzeit (Schließungs-Beginn);Schließungs-Dauer (Minuten);Datum (Schließungs-Ende);Uhrzeit (Schließungs-Ende);Grund;Eingetragen am;Geändert am;Typ\n";
        $csv .= "Closure Handler Hospital;Innere Medizin;Kardiologie;Notfallversorgung;01.01.2026;00:10:00;60;01.01.2026;01:10:00;Überlastung der Notaufnahme;01.01.2026 00:20:22;01.01.2026 00:20:22;Klinik\n";

        $importsBaseDir = (string) self::getContainer()->getParameter('app.imports_base_dir');
        $projectDir = (string) self::getContainer()->getParameter('kernel.project_dir');
        $targetDir = $importsBaseDir.'/_tests/closure-handler/'.bin2hex(random_bytes(4));
        if (!is_dir($targetDir) && !mkdir($targetDir, 0775, true) && !is_dir($targetDir)) {
            self::fail('Unable to create imports test directory: '.$targetDir);
        }
        $absolutePath = $targetDir.'/closure.csv';
        self::assertNotFalse(file_put_contents($absolutePath, $csv));
        $storedPath = ltrim(str_replace('\\', '/', (string) preg_replace(
            '#^'.preg_quote($projectDir, '#').'/?#',
            '',
            $absolutePath,
        )), '/');

        return ['id' => $this->persistImport($owner, $hospital, ImportType::CLOSURE, $storedPath), 'path' => $absolutePath];
    }

    private function betaOwner(): User
    {
        return UserFactory::createOne([
            'username' => 'closure-beta-'.bin2hex(random_bytes(4)),
            'roles' => ['ROLE_USER', 'ROLE_PARTICIPANT'],
        ]);
    }

    private function hospitalOwnedBy(User $owner, string $name = 'Closure Permission Hospital'): Hospital
    {
        $state = StateFactory::createOne();
        $dispatch = DispatchAreaFactory::createOne(['state' => $state]);

        return HospitalFactory::createOne([
            'name' => $name,
            'owner' => $owner,
            'state' => $state,
            'dispatchArea' => $dispatch,
        ]);
    }

    private function persistImport(User $creator, Hospital $hospital, ImportType $type, string $filePath): int
    {
        $import = new Import()
            ->setName('Closure handler')
            ->setHospital($this->em->getReference(Hospital::class, $hospital->getId()))
            ->setCreatedBy($this->em->getReference(User::class, $creator->getId()))
            ->setType($type)
            ->setStatus(ImportStatus::PENDING)
            ->setFilePath($filePath)
            ->setFileExtension('csv')
            ->setFileMimeType('text/csv')
            ->setFileSize(10)
            ->setRunCount(0)
            ->setRunTime(0)
            ->setRowCount(0);
        $this->em->persist($import);
        $this->em->flush();

        return (int) $import->getId();
    }
}
