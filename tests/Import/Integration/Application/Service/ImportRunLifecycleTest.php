<?php

declare(strict_types=1);

namespace App\Tests\Import\Integration\Application\Service;

use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Application\DTO\ImportRunContext;
use App\Import\Application\DTO\ImportRunOutcome;
use App\Import\Application\Event\ImportCompleted;
use App\Import\Application\Event\ImportFailed;
use App\Import\Application\Message\ImportAllocationsMessage;
use App\Import\Application\Service\ImportRunLifecycle;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Entity\ImportBatchRun;
use App\Import\Domain\Entity\ImportBatchRunItem;
use App\Import\Domain\Entity\ImportRun;
use App\Import\Domain\Enum\ImportBatchRunItemStatus;
use App\Import\Domain\Enum\ImportRunReasonCode;
use App\Import\Domain\Enum\ImportRunStatus;
use App\Import\Domain\Enum\ImportRunTrigger;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Import\Infrastructure\Repository\ImportRunRepository;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Uid\Uuid;

final class ImportRunLifecycleTest extends DatabaseKernelTestCase
{
    use ClockSensitiveTrait;

    private EntityManagerInterface $em;
    private ImportRunLifecycle $lifecycle;
    private ImportRunRepository $runs;

    protected function setUp(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-03-15 10:00:00', new \DateTimeZone('Europe/Berlin')));
        $container = self::getContainer();
        $this->em = $container->get(EntityManagerInterface::class);
        $this->lifecycle = $container->get(ImportRunLifecycle::class);
        $this->runs = $container->get(ImportRunRepository::class);
    }

    public function testRegisterCreatesQueuedRunAndMakesItCurrent(): void
    {
        $importId = $this->createImport(runCount: 0);
        $initiator = UserFactory::createOne(['username' => 'run-initiator']);

        $run = $this->lifecycle->register($importId, ImportRunTrigger::Console, $initiator->getId());

        $this->em->clear();
        $stored = $this->runs->find($run->getId());
        self::assertInstanceOf(ImportRun::class, $stored);
        self::assertSame(ImportRunStatus::Queued, $stored->getStatus());
        self::assertSame(ImportRunTrigger::Console, $stored->getTrigger());
        self::assertSame($importId, $stored->getImport()->getId());
        self::assertEquals(new \DateTimeImmutable('2026-03-15 10:00:00', new \DateTimeZone('Europe/Berlin')), $stored->getCreatedAt());
        self::assertSame($initiator->getId(), $stored->getInitiatedBy()?->getId());
        self::assertNull($stored->getStartedAt());
        self::assertEquals($run->getId(), $this->import($importId)->getCurrentRunId());
        self::assertSame(0, $this->import($importId)->getRunCount());
    }

    public function testRegisteringANewRunSupersedesTheUnfinishedPreviousRunAndItsBatchItem(): void
    {
        $importId = $this->createImport(runCount: 0);
        $item = $this->createBatchItem($importId);

        $previous = $this->lifecycle->register($importId, ImportRunTrigger::BatchRequeue, null, $item);
        $next = $this->lifecycle->register($importId, ImportRunTrigger::Console);

        $this->em->clear();
        $previousRun = $this->runs->find($previous->getId());
        self::assertInstanceOf(ImportRun::class, $previousRun);
        self::assertSame(ImportRunStatus::Superseded, $previousRun->getStatus());
        self::assertNotNull($previousRun->getFinishedAt());
        self::assertSame(ImportBatchRunItemStatus::Superseded, $previousRun->getBatchRunItem()?->getStatus());

        $import = $this->import($importId);
        self::assertEquals($next->getId(), $import->getCurrentRunId());
        self::assertSame(1, $import->getRunCount(), 'A superseded run is a finished run.');
        self::assertCount(2, $this->runs->findByImportId($importId));
    }

    public function testAFailingDispatchRollsBackTheRegistration(): void
    {
        $importId = $this->createImport(runCount: 0);
        $item = $this->createBatchItem($importId);
        $previous = $this->lifecycle->register($importId, ImportRunTrigger::BatchRequeue, null, $item);

        // The state after the failed dispatch is the spec, so the exception is caught here.
        $error = null;
        try {
            $this->lifecycle->register($importId, ImportRunTrigger::BatchRequeue, null, $item, static function (): never {
                throw new \RuntimeException('bus down');
            });
        } catch (\RuntimeException $e) {
            $error = $e;
        }
        // The caller may flush again after a failed dispatch (the requeue batch does).
        $this->em->flush();

        self::assertSame('bus down', $error?->getMessage(), 'The dispatch error propagates.');
        $this->em->clear();
        self::assertCount(1, $this->runs->findByImportId($importId), 'No run without a queued message is left behind.');
        $previousRun = $this->runs->find($previous->getId());
        self::assertInstanceOf(ImportRun::class, $previousRun);
        self::assertSame(ImportRunStatus::Queued, $previousRun->getStatus(), 'The previous run is not superseded by a rolled back registration.');
        self::assertEquals($previous->getId(), $this->import($importId)->getCurrentRunId());
        self::assertSame(0, $this->import($importId)->getRunCount());
        self::assertEquals($previous->getId(), $previousRun->getBatchRunItem()?->getImportRun()?->getId());
    }

    public function testRegisteringANewRunKeepsAFinishedPreviousRun(): void
    {
        $importId = $this->createImport(runCount: 0);
        $previous = $this->lifecycle->register($importId, ImportRunTrigger::Console);
        self::assertTrue($this->lifecycle->fail($this->contextFor($importId, $previous), ImportRunReasonCode::FileNotFound));

        $this->lifecycle->register($importId, ImportRunTrigger::Console);

        $this->em->clear();
        $previousRun = $this->runs->find($previous->getId());
        self::assertInstanceOf(ImportRun::class, $previousRun);
        self::assertSame(ImportRunStatus::Failed, $previousRun->getStatus());
        self::assertSame(ImportRunReasonCode::FileNotFound, $previousRun->getReasonCode());
        self::assertSame(1, $this->import($importId)->getRunCount());
    }

    public function testStartClaimsTheQueuedCurrentRun(): void
    {
        $importId = $this->createImport(runCount: 0);
        $run = $this->lifecycle->register($importId, ImportRunTrigger::Console);

        $context = $this->lifecycle->start(new ImportAllocationsMessage($importId, $run->getId()->toRfc4122()));

        self::assertInstanceOf(ImportRunContext::class, $context);
        self::assertFalse($context->resumed);
    }

    public function testARedeliveredMessageResumesTheRunningRun(): void
    {
        $importId = $this->createImport(runCount: 0);
        $run = $this->lifecycle->register($importId, ImportRunTrigger::Console);
        $message = new ImportAllocationsMessage($importId, $run->getId()->toRfc4122());
        $this->lifecycle->start($message);

        $redelivered = $this->lifecycle->start($message);

        self::assertInstanceOf(ImportRunContext::class, $redelivered);
        self::assertTrue($redelivered->resumed, 'A redelivered message resumes the running run.');
    }

    public function testStartDoesNotProcessAFinishedRunAgain(): void
    {
        $importId = $this->createImport(runCount: 0);
        $run = $this->lifecycle->register($importId, ImportRunTrigger::Console);
        $message = new ImportAllocationsMessage($importId, $run->getId()->toRfc4122());
        $context = $this->lifecycle->start($message);
        self::assertInstanceOf(ImportRunContext::class, $context);
        $this->lifecycle->fail($context, ImportRunReasonCode::ProcessingError);

        $restarted = $this->lifecycle->start($message);

        self::assertNull($restarted, 'A finished run is not processed again.');
    }

    public function testStartIgnoresMessagesOfASupersededRun(): void
    {
        $importId = $this->createImport(runCount: 0);
        $old = $this->lifecycle->register($importId, ImportRunTrigger::Console);
        $this->lifecycle->register($importId, ImportRunTrigger::Console);

        $context = $this->lifecycle->start(new ImportAllocationsMessage($importId, $old->getId()->toRfc4122()));

        self::assertNull($context);
    }

    #[DataProvider('foreignRunIds')]
    public function testStartIgnoresMessagesWithARunIdThatIsNotTheCurrentRun(string $runId): void
    {
        $importId = $this->createImport(runCount: 0);
        $this->lifecycle->register($importId, ImportRunTrigger::Console);

        $context = $this->lifecycle->start(new ImportAllocationsMessage($importId, $runId));

        self::assertNull($context);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function foreignRunIds(): iterable
    {
        yield 'unknown run' => ['0198a5b2-7c3d-7e4f-8a1b-2c3d4e5f6a7b'];
        yield 'not a uuid' => ['not-a-uuid'];
    }

    public function testFailEndsTheRunAndDispatchesImportFailed(): void
    {
        $importId = $this->createImport(runCount: 0);
        [$run, $context] = $this->startedRun($importId);
        $events = $this->recordImportFailedEvents();

        $ended = $this->lifecycle->fail($context, ImportRunReasonCode::InvalidFile);

        self::assertTrue($ended);
        self::assertCount(1, $events);
        self::assertSame($run->getId()->toRfc4122(), $events[0]->runId);
        self::assertSame(ImportRunReasonCode::InvalidFile, $events[0]->reasonCode);
        $this->em->clear();
        self::assertSame(ImportRunReasonCode::InvalidFile, $this->runs->find($run->getId())?->getReasonCode());
        $import = $this->import($importId);
        self::assertSame(ImportStatus::FAILED, $import->getStatus());
        self::assertSame(1, $import->getRunCount());
    }

    public function testASecondFailOfAnEndedRunChangesNothing(): void
    {
        $importId = $this->createImport(runCount: 0);
        [$run, $context] = $this->startedRun($importId);
        $this->lifecycle->fail($context, ImportRunReasonCode::InvalidFile);
        $events = $this->recordImportFailedEvents();

        $ended = $this->lifecycle->fail($context, ImportRunReasonCode::ProcessingError);

        self::assertFalse($ended);
        self::assertSame([], $events->getArrayCopy(), 'Only the winner dispatches the event.');
        $this->em->clear();
        self::assertSame(ImportRunReasonCode::InvalidFile, $this->runs->find($run->getId())?->getReasonCode());
        self::assertSame(1, $this->import($importId)->getRunCount());
    }

    public function testRetriesExhaustedAfterTheRunEndedChangesNothing(): void
    {
        $importId = $this->createImport(runCount: 0);
        [$run, $context] = $this->startedRun($importId);
        $this->lifecycle->fail($context, ImportRunReasonCode::InvalidFile);
        $events = $this->recordImportFailedEvents();

        $ended = $this->lifecycle->failAfterRetriesExhausted(new ImportAllocationsMessage($importId, $run->getId()->toRfc4122()));

        self::assertFalse($ended);
        self::assertSame([], $events->getArrayCopy(), 'Only the winner dispatches the event.');
        $this->em->clear();
        self::assertSame(ImportRunReasonCode::InvalidFile, $this->runs->find($run->getId())?->getReasonCode());
        self::assertSame(1, $this->import($importId)->getRunCount());
    }

    public function testRetriesExhaustedEndsAnOpenRunAsFailed(): void
    {
        $importId = $this->createImport(runCount: 0);
        $run = $this->lifecycle->register($importId, ImportRunTrigger::Console);
        $message = new ImportAllocationsMessage($importId, $run->getId()->toRfc4122());
        $this->lifecycle->start($message);

        self::assertTrue($this->lifecycle->failAfterRetriesExhausted($message));

        $this->em->clear();
        $stored = $this->runs->find($run->getId());
        self::assertInstanceOf(ImportRun::class, $stored);
        self::assertSame(ImportRunStatus::Failed, $stored->getStatus());
        self::assertSame(ImportRunReasonCode::RetriesExhausted, $stored->getReasonCode());
    }

    public function testFailingASupersededRunChangesNothing(): void
    {
        $importId = $this->createImport(runCount: 0);
        $old = $this->lifecycle->register($importId, ImportRunTrigger::Console);
        $context = $this->lifecycle->start(new ImportAllocationsMessage($importId, $old->getId()->toRfc4122()));
        self::assertInstanceOf(ImportRunContext::class, $context);
        $this->lifecycle->register($importId, ImportRunTrigger::Console);

        self::assertFalse($this->lifecycle->fail($context, ImportRunReasonCode::ProcessingError));

        $this->em->clear();
        self::assertSame(ImportRunStatus::Superseded, $this->runs->find($old->getId())?->getStatus());
        self::assertSame(ImportStatus::PENDING, $this->import($importId)->getStatus());
    }

    public function testRunsAreDeletedWithTheirImport(): void
    {
        $importId = $this->createImport(runCount: 0);
        $this->lifecycle->register($importId, ImportRunTrigger::Console);
        $this->lifecycle->register($importId, ImportRunTrigger::Console);
        $this->em->clear();

        $this->em->remove($this->import($importId));
        $this->em->flush();

        self::assertSame([], $this->runs->findByImportId($importId));
    }

    public function testRegisteringARunForAMissingImportFails(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->lifecycle->register(2_147_483_647, ImportRunTrigger::Console);
    }

    public function testACurrentRunIdWithoutRunIsReplacedWithoutSuperseding(): void
    {
        $importId = $this->createImport(runCount: 0);
        $this->em->getConnection()->executeStatement(
            'UPDATE import SET current_run_id = :runId WHERE id = :id',
            ['runId' => Uuid::v7()->toRfc4122(), 'id' => $importId],
        );
        $this->em->clear();

        $run = $this->lifecycle->register($importId, ImportRunTrigger::Console);

        $this->em->clear();
        self::assertEquals($run->getId(), $this->import($importId)->getCurrentRunId());
        self::assertSame(0, $this->import($importId)->getRunCount());
    }

    public function testRollbackWithAClosedEntityManagerKeepsTheOriginalError(): void
    {
        $importId = $this->createImport(runCount: 0);

        // The state after the failed dispatch is the spec, so the exception is caught here.
        $error = null;
        try {
            $this->lifecycle->register($importId, ImportRunTrigger::Console, null, null, function (): never {
                $this->em->close();

                throw new \RuntimeException('worker died');
            });
        } catch (\RuntimeException $e) {
            $error = $e;
        }

        self::assertSame('worker died', $error?->getMessage(), 'The dispatch error propagates.');
        self::getContainer()->get('doctrine')->resetManager();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertSame([], self::getContainer()->get(ImportRunRepository::class)->findByImportId($importId));
        self::assertTrue($em->isOpen());
    }

    public function testStartResetsAClosedEntityManager(): void
    {
        $importId = $this->createImport(runCount: 0);
        $run = $this->lifecycle->register($importId, ImportRunTrigger::Console);
        $this->em->close();

        $context = $this->lifecycle->start(new ImportAllocationsMessage($importId, $run->getId()->toRfc4122()));

        self::assertInstanceOf(ImportRunContext::class, $context);
    }

    #[DataProvider('messagesWithoutARunToStart')]
    public function testStartIgnoresMessagesWithoutARunToStart(ImportAllocationsMessage $message): void
    {
        $context = $this->lifecycle->start($message);

        self::assertNull($context);
    }

    /**
     * @return iterable<string, array{ImportAllocationsMessage}>
     */
    public static function messagesWithoutARunToStart(): iterable
    {
        yield 'legacy message without run id' => [new ImportAllocationsMessage(1)];
        yield 'missing import' => [new ImportAllocationsMessage(2_147_483_647, '0198a5b2-7c3d-7e4f-8a1b-2c3d4e5f6a7b')];
    }

    public function testRetriesExhaustedIgnoresLegacyMessages(): void
    {
        $ended = $this->lifecycle->failAfterRetriesExhausted(new ImportAllocationsMessage(1));

        self::assertFalse($ended);
    }

    public function testFailedEvaluationRollsBackAndKeepsTheRunOpen(): void
    {
        $importId = $this->createImport(runCount: 0);
        [$run, $context] = $this->startedRun($importId);

        // The state after the failed evaluation is the spec, so the exception is caught here.
        $error = null;
        try {
            $this->lifecycle->finish($context, static function (Import $import): ImportRunOutcome {
                $import->setName('Never committed');

                throw new \RuntimeException('deduplication failed');
            });
        } catch (\RuntimeException $e) {
            $error = $e;
        }

        self::assertSame('deduplication failed', $error?->getMessage(), 'The evaluation error propagates.');
        $this->em->clear();
        self::assertSame(ImportRunStatus::Running, $this->runs->find($run->getId())?->getStatus());
        self::assertNotSame('Never committed', $this->import($importId)->getName());
        self::assertFalse($this->em->getConnection()->isTransactionActive());
    }

    public function testFinishCommitsTheEvaluatedResultAndDispatchesImportCompleted(): void
    {
        $importId = $this->createImport(runCount: 0);
        $run = $this->lifecycle->register($importId, ImportRunTrigger::Console);
        $context = $this->lifecycle->start(new ImportAllocationsMessage($importId, $run->getId()->toRfc4122()));
        self::assertInstanceOf(ImportRunContext::class, $context);
        $completed = [];
        self::getContainer()->get(EventDispatcherInterface::class)
            ->addListener(ImportCompleted::class, static function (ImportCompleted $event) use (&$completed): void {
                $completed[] = $event->runId;
            });

        $outcome = $this->lifecycle->finish($context, static function (Import $import): ImportRunOutcome {
            $import->markAsPartial(total: 10, ok: 8, rejected: 2, runtimeMs: 5);

            return ImportRunOutcome::fromEvaluatedImport($import);
        });

        self::assertSame(ImportRunStatus::Partial, $outcome?->status);
        self::assertSame([$run->getId()->toRfc4122()], $completed);
        $this->em->clear();
        $stored = $this->runs->find($run->getId());
        self::assertInstanceOf(ImportRun::class, $stored);
        self::assertSame(8, $stored->getRowsOk());
        self::assertSame(2, $stored->getRowsRejected());
        self::assertSame(1, $this->import($importId)->getRunCount());
    }

    /**
     * @return array{ImportRun, ImportRunContext}
     */
    private function startedRun(int $importId): array
    {
        $run = $this->lifecycle->register($importId, ImportRunTrigger::Console);
        $context = $this->lifecycle->start(new ImportAllocationsMessage($importId, $run->getId()->toRfc4122()));
        self::assertInstanceOf(ImportRunContext::class, $context);

        return [$run, $context];
    }

    /**
     * @return \ArrayObject<int, ImportFailed>
     */
    private function recordImportFailedEvents(): \ArrayObject
    {
        /** @var \ArrayObject<int, ImportFailed> $events */
        $events = new \ArrayObject();
        self::getContainer()->get(EventDispatcherInterface::class)
            ->addListener(ImportFailed::class, static function (ImportFailed $event) use ($events): void {
                $events[] = $event;
            });

        return $events;
    }

    private function contextFor(int $importId, ImportRun $run): ImportRunContext
    {
        return new ImportRunContext($importId, $run->getId());
    }

    private function createImport(int $runCount): int
    {
        $user = UserFactory::createOne();
        $state = StateFactory::createOne();
        $dispatchArea = DispatchAreaFactory::createOne(['state' => $state]);
        $hospital = HospitalFactory::createOne(['state' => $state, 'dispatchArea' => $dispatchArea]);

        $import = ImportFactory::createOne([
            'hospital' => $hospital,
            'createdBy' => $user,
            'type' => ImportType::ALLOCATION,
            'status' => ImportStatus::PENDING,
            'runCount' => $runCount,
        ]);

        return (int) $import->getId();
    }

    private function createBatchItem(int $importId): ImportBatchRunItem
    {
        $batch = new ImportBatchRun();
        $item = new ImportBatchRunItem($importId, 'Batch item');
        $batch->addItem($item);
        $this->em->persist($batch);
        $this->em->flush();

        return $item;
    }

    private function import(int $importId): Import
    {
        $import = $this->em->find(Import::class, $importId);
        self::assertInstanceOf(Import::class, $import);

        return $import;
    }
}
