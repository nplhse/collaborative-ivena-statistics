<?php

declare(strict_types=1);

namespace App\Tests\Import\Integration\Application\MessageHandler;

use App\Import\Application\Event\ImportFailed;
use App\Import\Application\Message\ImportAllocationsMessage;
use App\Import\Application\Service\ImportRunLifecycle;
use App\Import\Domain\Entity\ImportRun;
use App\Import\Domain\Enum\ImportRunReasonCode;
use App\Import\Domain\Enum\ImportRunStatus;
use App\Import\Domain\Enum\ImportRunTrigger;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Infrastructure\EventSubscriber\ImportRunRetriesExhaustedSubscriber;
use App\Import\Infrastructure\Repository\ImportRunRepository;
use App\Statistics\Application\Contract\AllocationStatsProjectionRebuildInterface;
use App\Statistics\Application\Contract\ClosureRebuildRequestInterface;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception\DeadlockException;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;

/**
 * A failed run removes what it wrote and nothing else. Every fixture holds 1 valid allocation.
 */
final class ImportAllocationsMessageHandlerFailedRunRowsTest extends ImportAllocationsMessageHandlerTestCase
{
    public function testRejectionRatioDiscardsTheRowsAndKeepsRecordRejectsAndFile(): void
    {
        ['id' => $sourceId, 'csvPath' => $csvPath] = $this->arrangeSingleRowSuccessfulCsvImport();
        // 1 valid + 1 rejected row: 50 % rejected.
        $id = $this->arrangeImportOfSameHospital($sourceId, $this->csvWithRejectedRows($csvPath, 1));

        $this->processInNewRun($id);

        $this->em->clear();
        $import = $this->imports->find($id);
        self::assertNotNull($import);
        self::assertSame(ImportStatus::FAILED, $import->getStatus());
        self::assertSame(2, $import->getRowCount());
        self::assertSame(1, $import->getRowsPassed());
        self::assertSame(1, $import->getRowsRejected());
        self::assertSame(0, $this->countAllocationsForImport($id));
        self::assertSame(0, $this->countProjectionRowsForImport($id));
        self::assertSame(1, $this->countRejectsForImport($id));
        self::assertNotNull($import->getFilePath());
    }

    public function testNonRetryableErrorDiscardsTheRowsOfTheRun(): void
    {
        $persister = $this->hookPersister();
        ['id' => $id] = $this->arrangeSingleRowSuccessfulCsvImport();
        // The written row reaches the projection, then the run breaks.
        $persister->afterNextFlush(function () use ($id): never {
            self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class)->rebuildForImport($id);

            throw new \RuntimeException('broken');
        });

        $this->processInNewRun($id);

        $this->em->clear();
        self::assertSame(ImportStatus::FAILED, $this->imports->find($id)?->getStatus());
        self::assertSame(0, $this->countAllocationsForImport($id));
        self::assertSame(0, $this->countProjectionRowsForImport($id));
    }

    public function testRetriesExhaustedEndTheRunAndDiscardItsRows(): void
    {
        ['id' => $id, 'message' => $message, 'error' => $deadlock] = $this->arrangeRunInterruptedByARetryableError();

        self::getContainer()->get(ImportRunRetriesExhaustedSubscriber::class)
            ->onMessageFailed(new WorkerMessageFailedEvent(new Envelope($message), 'async_priority_high', $deadlock));

        $this->em->clear();
        $run = self::getContainer()->get(ImportRunRepository::class)->find($message->runId);
        self::assertInstanceOf(ImportRun::class, $run);
        self::assertSame(ImportRunStatus::Failed, $run->getStatus());
        self::assertSame(ImportRunReasonCode::RetriesExhausted, $run->getReasonCode());
        self::assertSame(ImportStatus::FAILED, $this->imports->find($id)?->getStatus());
        self::assertSame(0, $this->countAllocationsForImport($id));
    }

    public function testFailedPreconditionOnAReprocessKeepsTheRowsOfTheLastSuccessfulRun(): void
    {
        ['id' => $id, 'csvPath' => $csvPath] = $this->arrangeSingleRowSuccessfulCsvImport();
        $this->processInNewRun($id);
        self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class)->rebuildForImport($id);
        \unlink($csvPath);

        $this->processInNewRun($id);

        $this->em->clear();
        self::assertSame(ImportStatus::FAILED, $this->imports->find($id)?->getStatus());
        self::assertSame(1, $this->countAllocationsForImport($id));
        self::assertSame(1, $this->countProjectionRowsForImport($id));
    }

    public function testAFailingFollowUpDoesNotChangeTheEndedRun(): void
    {
        $container = self::getContainer();
        $rebuildRequests = $this->createStub(ClosureRebuildRequestInterface::class);
        $rebuildRequests->method('requestVolume')->willThrowException(new \RuntimeException('rebuild request failed'));
        $container->set(ClosureRebuildRequestInterface::class, $rebuildRequests);
        ['id' => $sourceId, 'csvPath' => $csvPath] = $this->arrangeSingleRowSuccessfulCsvImport();
        $id = $this->arrangeImportOfSameHospital($sourceId, $this->csvWithRejectedRows($csvPath, 1));
        /** @var list<int> $failed */
        $failed = [];
        $container->get(EventDispatcherInterface::class)->addListener(ImportFailed::class, static function (ImportFailed $event) use (&$failed): void {
            $failed[] = $event->importId;
        });

        $this->processInNewRun($id);

        $this->em->clear();
        self::assertSame([$id], $failed, 'The outcome is still reported.');
        self::assertSame(ImportStatus::FAILED, $this->imports->find($id)?->getStatus());
        self::assertSame(0, $this->countAllocationsForImport($id));
    }

    /**
     * A run that wrote its row and then hit a deadlock; Messenger caught the error to retry the message.
     *
     * @return array{id: int, message: ImportAllocationsMessage, error: DeadlockException}
     */
    private function arrangeRunInterruptedByARetryableError(): array
    {
        $persister = $this->hookPersister();
        ['id' => $id] = $this->arrangeSingleRowSuccessfulCsvImport();
        $run = self::getContainer()->get(ImportRunLifecycle::class)->register($id, ImportRunTrigger::Console);
        $message = new ImportAllocationsMessage($id, $run->getId()->toRfc4122());
        $deadlock = new DeadlockException(new class('deadlock detected') extends AbstractException {
        }, null);
        $persister->afterNextFlush(static fn (): never => throw $deadlock);

        try {
            $this->handler()->__invoke($message);
        } catch (DeadlockException) {
            // Messenger keeps the message for the next attempt.
        }

        return ['id' => $id, 'message' => $message, 'error' => $deadlock];
    }
}
