<?php

declare(strict_types=1);

namespace App\Tests\Import\Integration\Infrastructure\EventSubscriber;

use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Application\Contracts\FailedImportRunDataRemoverInterface;
use App\Import\Application\Message\ImportAllocationsMessage;
use App\Import\Application\Service\ImportBatchCompletion;
use App\Import\Application\Service\ImportMilestoneRecorder;
use App\Import\Application\Service\ImportRunLifecycle;
use App\Import\Domain\Entity\ImportRun;
use App\Import\Domain\Enum\ImportRunReasonCode;
use App\Import\Domain\Enum\ImportRunStatus;
use App\Import\Domain\Enum\ImportRunTrigger;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use App\Import\Infrastructure\EventSubscriber\ImportRunRetriesExhaustedSubscriber;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Import\Infrastructure\Monitoring\ImportRunTelemetry;
use App\Import\Infrastructure\Repository\ImportRunRepository;
use App\Shared\Infrastructure\Audit\AuditContext;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;

final class ImportRunRetriesExhaustedSubscriberTest extends DatabaseKernelTestCase
{
    use ClockSensitiveTrait;

    /** @var list<array{string, array<string, mixed>}> */
    private array $criticalLogs = [];

    protected function setUp(): void
    {
        self::bootKernel();
        self::mockTime('2026-03-15 10:00:00');
    }

    public function testEndsTheRunAsFailedOnceMessengerGivesUp(): void
    {
        $run = $this->registerRun(ImportStatus::PENDING);
        $event = $this->failedEvent(new ImportAllocationsMessage($run->getImport()->getId() ?? 0, $run->getId()->toRfc4122()));

        $this->subscriber()->onMessageFailed($event);

        $stored = $this->reloadRun($run);
        self::assertSame(ImportRunStatus::Failed, $stored->getStatus());
        self::assertSame(ImportRunReasonCode::RetriesExhausted, $stored->getReasonCode());
        self::assertSame([], $this->criticalLogs);
    }

    public function testIgnoresFailuresThatWillBeRetried(): void
    {
        $run = $this->registerRun(ImportStatus::PENDING);
        $event = $this->failedEvent(new ImportAllocationsMessage($run->getImport()->getId() ?? 0, $run->getId()->toRfc4122()));
        $event->setForRetry();

        $this->subscriber()->onMessageFailed($event);

        self::assertSame(ImportRunStatus::Queued, $this->reloadRun($run)->getStatus());
    }

    public function testIgnoresMessagesOfOtherTypes(): void
    {
        $run = $this->registerRun(ImportStatus::PENDING);

        $this->subscriber()->onMessageFailed($this->failedEvent(new \stdClass()));

        self::assertSame(ImportRunStatus::Queued, $this->reloadRun($run)->getStatus());
        self::assertSame([], $this->criticalLogs);
    }

    public function testIgnoresLegacyMessagesWithoutRunId(): void
    {
        $run = $this->registerRun(ImportStatus::PENDING);
        $event = $this->failedEvent(new ImportAllocationsMessage($run->getImport()->getId() ?? 0));

        $this->subscriber()->onMessageFailed($event);

        self::assertSame(ImportRunStatus::Queued, $this->reloadRun($run)->getStatus());
        self::assertSame([], $this->criticalLogs);
    }

    public function testErrorsWhileEndingTheRunAreLoggedAndDoNotBreakTheWorker(): void
    {
        // A running allocation import owns its rows, so failing the run removes them inside the transaction.
        $run = $this->registerRun(ImportStatus::RUNNING);
        $importId = $run->getImport()->getId() ?? 0;
        $remover = $this->createStub(FailedImportRunDataRemoverInterface::class);
        $remover->method('removeRowsOfFailedRun')->willThrowException(new \RuntimeException('database gone'));
        $event = $this->failedEvent(new ImportAllocationsMessage($importId, $run->getId()->toRfc4122()));

        $this->subscriber($this->lifecycleWith($remover))->onMessageFailed($event);

        self::assertCount(1, $this->criticalLogs);
        [$message, $context] = $this->criticalLogs[0];
        self::assertSame('import.run.retries_exhausted_not_recorded', $message);
        self::assertSame($importId, $context['id']);
        self::assertSame('database gone', $context['msg']);
        self::assertSame(ImportRunStatus::Queued, $this->reloadRun($run)->getStatus(), 'The run stays open.');
    }

    private function subscriber(?ImportRunLifecycle $lifecycle = null): ImportRunRetriesExhaustedSubscriber
    {
        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('critical')->willReturnCallback(function (string $message, array $context = []): void {
            $this->criticalLogs[] = [$message, $context];
        });

        return new ImportRunRetriesExhaustedSubscriber(
            $lifecycle ?? self::getContainer()->get(ImportRunLifecycle::class),
            $logger,
            self::getContainer()->get(ImportRunTelemetry::class),
        );
    }

    private function lifecycleWith(FailedImportRunDataRemoverInterface $remover): ImportRunLifecycle
    {
        $container = self::getContainer();

        return new ImportRunLifecycle(
            $container->get(ManagerRegistry::class),
            $container->get(EventDispatcherInterface::class),
            $container->get(AuditContext::class),
            new NullLogger(),
            $container->get(ImportMilestoneRecorder::class),
            $container->get(ImportBatchCompletion::class),
            $container->get(ClockInterface::class),
            $remover,
        );
    }

    private function registerRun(ImportStatus $status): ImportRun
    {
        $state = StateFactory::createOne();
        $import = ImportFactory::createOne([
            'hospital' => HospitalFactory::createOne(['state' => $state, 'dispatchArea' => DispatchAreaFactory::createOne(['state' => $state])]),
            'createdBy' => UserFactory::createOne(),
            'type' => ImportType::ALLOCATION,
            'status' => $status,
            'runCount' => 1,
        ]);

        return self::getContainer()->get(ImportRunLifecycle::class)->register((int) $import->getId(), ImportRunTrigger::Console);
    }

    private function reloadRun(ImportRun $run): ImportRun
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $stored = self::getContainer()->get(ImportRunRepository::class)->find($run->getId());
        self::assertInstanceOf(ImportRun::class, $stored);

        return $stored;
    }

    private function failedEvent(object $message): WorkerMessageFailedEvent
    {
        return new WorkerMessageFailedEvent(new Envelope($message), 'async_priority_high', new \RuntimeException('handler failed'));
    }
}
