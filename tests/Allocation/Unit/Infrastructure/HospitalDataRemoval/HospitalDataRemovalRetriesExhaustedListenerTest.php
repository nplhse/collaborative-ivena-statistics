<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\Infrastructure\HospitalDataRemoval;

use App\Allocation\Application\Event\HospitalDataRemovalFinished;
use App\Allocation\Application\HospitalDataRemoval\RemoveHospitalDataMessage;
use App\Allocation\Infrastructure\HospitalDataRemoval\HospitalDataRemovalRetriesExhaustedListener;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;

/**
 * A removal of hospital data ends as failed only once Messenger gives up on its job (#2693).
 */
final class HospitalDataRemovalRetriesExhaustedListenerTest extends TestCase
{
    use HospitalDataRemovalRunFakes;

    /** @var list<array{string, array<array-key, mixed>}> */
    private array $criticalLogs = [];

    protected function setUp(): void
    {
        $this->pendingHospital();
        $this->runSteps = ['encounters' => ['status' => 'completed', 'counts' => ['encounters' => 2]], 'imports' => ['status' => 'failed'], 'kpi' => ['status' => 'pending']];
    }

    public function testNothingChangesWhileARetryFollows(): void
    {
        $event = $this->failedEvent(new RemoveHospitalDataMessage(3, 7, 42));
        $event->setForRetry();

        $this->listener()->onMessageFailed($event);

        self::assertSame('running', $this->runStatus);
        self::assertSame([], $this->auditEntries);
        self::assertSame([], $this->finishedEvents);
    }

    public function testTheRunFailsOnceNoRetryFollows(): void
    {
        $this->listener()->onMessageFailed($this->failedEvent(new RemoveHospitalDataMessage(3, 7, 42)));

        self::assertSame('failed', $this->runStatus);
        self::assertCount(1, $this->auditEntries);
        self::assertSame('failed', $this->auditEntries[0]->getOutcome());
        self::assertSame(['routine_version' => 2, 'outcome' => 'failed', 'failed_step' => 'imports'], self::intentMetadata($this->auditEntries[0]));
        self::assertEquals([new HospitalDataRemovalFinished(7, 3, 42, false)], $this->finishedEvents);
        self::assertTrue($this->hospital->isDataRemovalPending(), 'the hospital stays blocked until the removal succeeds');
        self::assertSame([], $this->criticalLogs);
    }

    public function testWithoutAFailedStepTheAuditEntryNamesNone(): void
    {
        $this->runSteps = ['encounters' => ['status' => 'pending']];

        $this->listener()->onMessageFailed($this->failedEvent(new RemoveHospitalDataMessage(3, 7, 42)));

        self::assertSame(['routine_version' => 2, 'outcome' => 'failed', 'failed_step' => null], self::intentMetadata($this->auditEntries[0]));
    }

    public function testOtherMessagesAreIgnored(): void
    {
        $this->listener()->onMessageFailed($this->failedEvent(new \stdClass()));

        self::assertSame('running', $this->runStatus);
        self::assertSame([], $this->auditEntries);
        self::assertSame([], $this->finishedEvents);
    }

    public function testARunThatIsAlreadyFinalStaysAsItIs(): void
    {
        $this->runStatus = 'completed';

        $this->listener()->onMessageFailed($this->failedEvent(new RemoveHospitalDataMessage(3, 7, 42)));

        self::assertSame('completed', $this->runStatus);
        self::assertSame([], $this->auditEntries);
        self::assertSame([], $this->finishedEvents);
    }

    public function testAHospitalWhoseRemovalIsNoLongerPendingStaysAsItIs(): void
    {
        $this->hospital->completeDataRemoval(new \DateTimeImmutable('2026-12-16 10:00:00'));

        $this->listener()->onMessageFailed($this->failedEvent(new RemoveHospitalDataMessage(3, 7, 42)));

        self::assertSame('running', $this->runStatus);
        self::assertSame([], $this->auditEntries);
        self::assertSame([], $this->finishedEvents);
    }

    public function testAnErrorWhileRecordingIsLoggedAndDoesNotBreakTheWorker(): void
    {
        $this->databaseFails = true;

        $this->listener()->onMessageFailed($this->failedEvent(new RemoveHospitalDataMessage(3, 7, 42)));

        self::assertSame([['hospital_data_removal.failure_not_recorded', ['hospital_id' => 3, 'run_id' => 7, 'ex' => \RuntimeException::class, 'msg' => 'Connection lost.']]], $this->criticalLogs);
        self::assertSame([], $this->finishedEvents);
    }

    private function listener(): HospitalDataRemovalRetriesExhaustedListener
    {
        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('critical')->willReturnCallback(function (string|\Stringable $message, array $context = []): void {
            $this->criticalLogs[] = [(string) $message, $context];
        });

        return new HospitalDataRemovalRetriesExhaustedListener($this->outcome($this->entityManager(), $this->progress()), $logger);
    }

    private function failedEvent(object $message): WorkerMessageFailedEvent
    {
        return new WorkerMessageFailedEvent(new Envelope($message), 'async_priority_low', new \RuntimeException('Disk full.'));
    }
}
