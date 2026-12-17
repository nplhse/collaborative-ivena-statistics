<?php

declare(strict_types=1);

namespace App\Tests\Import\Integration\Application\Service;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Application\DTO\ImportRequeueBatchOptions;
use App\Import\Application\DTO\ImportRequeueItemResult;
use App\Import\Application\ImportDispatchExitCode;
use App\Import\Application\Message\ImportAllocationsMessage;
use App\Import\Application\Service\ImportAllocationsDispatcher;
use App\Import\Application\Service\ImportBatchCompletion;
use App\Import\Application\Service\ImportFileStorage;
use App\Import\Application\Service\ImportRequeueBatchOrchestrator;
use App\Import\Application\Service\ImportRequeueResumeResolver;
use App\Import\Application\Service\ImportRequeueRunControl;
use App\Import\Application\Service\ImportRunLifecycle;
use App\Import\Domain\Entity\ImportBatchRun;
use App\Import\Domain\Entity\ImportBatchRunItem;
use App\Import\Domain\Enum\ImportBatchRunItemStatus;
use App\Import\Domain\Enum\ImportBatchRunStatus;
use App\Import\Domain\Enum\ImportRunReasonCode;
use App\Import\Domain\Enum\ImportType;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Import\Infrastructure\Repository\ImportBatchRunRepository;
use App\Import\Infrastructure\Repository\ImportRepository;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\CorrelationStamp;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Full runs use a stub bus: the test transport handles messages synchronously, which would run the import itself.
 */
final class ImportRequeueBatchOrchestratorTest extends DatabaseKernelTestCase
{
    use ClockSensitiveTrait;

    private const string NOW = '2026-03-15 10:00:00';

    private ClockInterface $clock;
    private User $creator;
    private Hospital $hospital;
    private string $sourceFile;
    private string $sourceDir;

    /** @var list<string|null> correlation ids of the messages the recording bus received */
    private array $correlationIds = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->clock = self::mockTime(self::NOW);
        $this->creator = UserFactory::createOne();
        $state = StateFactory::createOne();
        $this->hospital = HospitalFactory::createOne([
            'state' => $state,
            'dispatchArea' => DispatchAreaFactory::createOne(['state' => $state]),
        ]);
        $this->sourceFile = $this->storeSourceFile();
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->sourceDir);

        parent::tearDown();
    }

    /**
     * @param \Closure(list<int>): ImportRequeueBatchOptions $options
     * @param list<int>                                      $expectedIndexes
     */
    #[DataProvider('filterProvider')]
    public function testDryRunListsTheImportsMatchingTheFilters(\Closure $options, array $expectedIndexes): void
    {
        $ids = $this->allocationImports(3);

        $summary = $this->containerOrchestrator()->run($options($ids));

        $expectedIds = array_map(static fn (int $index): int => $ids[$index], $expectedIndexes);
        self::assertSame(ImportDispatchExitCode::SUCCESS, $summary->exitCode);
        self::assertSame(\count($expectedIds), $summary->wouldDispatch);
        self::assertSame($expectedIds, array_map(static fn (ImportRequeueItemResult $result): int => $result->importId, $summary->results));
        self::assertSame(array_fill(0, \count($expectedIds), 'would_dispatch'), array_map(static fn (ImportRequeueItemResult $result): string => $result->consoleStatus, $summary->results));
    }

    /**
     * @return iterable<string, array{\Closure(list<int>): ImportRequeueBatchOptions, list<int>}>
     */
    public static function filterProvider(): iterable
    {
        yield 'no filter' => [static fn (array $ids): ImportRequeueBatchOptions => new ImportRequeueBatchOptions(dryRun: true), [0, 1, 2]];
        yield 'from id' => [static fn (array $ids): ImportRequeueBatchOptions => new ImportRequeueBatchOptions(dryRun: true, fromId: $ids[1]), [1, 2]];
        yield 'limit' => [static fn (array $ids): ImportRequeueBatchOptions => new ImportRequeueBatchOptions(dryRun: true, limit: 2), [0, 1]];
        yield 'only id' => [static fn (array $ids): ImportRequeueBatchOptions => new ImportRequeueBatchOptions(dryRun: true, onlyId: $ids[2]), [2]];
        yield 'only ids' => [static fn (array $ids): ImportRequeueBatchOptions => new ImportRequeueBatchOptions(dryRun: true, onlyIds: [$ids[0], $ids[2]]), [0, 2]];
        yield 'empty only ids' => [static fn (array $ids): ImportRequeueBatchOptions => new ImportRequeueBatchOptions(dryRun: true, onlyIds: []), []];
    }

    public function testDryRunMarksImportsThatWouldFailBeforeReadingARow(): void
    {
        $ready = $this->import(ImportType::ALLOCATION);
        $missingFile = $this->import(ImportType::ALLOCATION, \dirname($this->sourceFile).'/missing.csv');
        $outsideBase = $this->import(ImportType::ALLOCATION, '../outside.csv');

        $summary = $this->containerOrchestrator()->run(new ImportRequeueBatchOptions(dryRun: true, onlyIds: [$ready, $missingFile, $outsideBase]));

        self::assertSame(1, $summary->wouldDispatch);
        self::assertSame(2, $summary->skipped);
        self::assertSame(
            ['would_dispatch', 'would_skip: file_not_found', 'would_skip: invalid_file_path'],
            array_map(static fn (ImportRequeueItemResult $result): string => $result->consoleStatus, $summary->results),
        );
    }

    public function testAnImportWithoutHospitalOrFilePathWouldBeSkipped(): void
    {
        // Both columns are filled for stored imports today; the check still covers the row shape it reads.
        $predictableFailure = new \ReflectionMethod(ImportRequeueBatchOrchestrator::class, 'predictableFailure');
        $orchestrator = $this->containerOrchestrator();

        self::assertSame(ImportRunReasonCode::MissingHospital, $predictableFailure->invoke($orchestrator, ['id' => 1, 'name' => null, 'filePath' => $this->sourceFile, 'hospitalId' => null]));
        self::assertSame(ImportRunReasonCode::MissingFilePath, $predictableFailure->invoke($orchestrator, ['id' => 1, 'name' => null, 'filePath' => null, 'hospitalId' => 1]));
    }

    public function testFullRunSkipsImportsThatWouldFailInsteadOfFailingThem(): void
    {
        $missingFile = $this->import(ImportType::ALLOCATION, \dirname($this->sourceFile).'/missing.csv');
        $ready = $this->import(ImportType::ALLOCATION);
        $imports = self::getContainer()->get(ImportRepository::class);
        $statusBefore = $imports->find($missingFile)?->getStatus();
        $dispatched = [];

        $summary = $this->orchestrator($this->recordingBus($dispatched))->run(new ImportRequeueBatchOptions(onlyIds: [$missingFile, $ready]));

        self::assertSame(ImportDispatchExitCode::SUCCESS, $summary->exitCode);
        self::assertSame(1, $summary->dispatched);
        self::assertSame(1, $summary->skipped);
        self::assertSame([$ready], array_map(static fn (ImportAllocationsMessage $message): int => $message->importId, $dispatched));
        $run = $this->reloadRun($summary->runId);
        self::assertSame([ImportBatchRunItemStatus::Skipped, ImportBatchRunItemStatus::Queued], $this->itemStatuses($run));
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::assertSame($statusBefore, $imports->find($missingFile)?->getStatus(), 'A skipped import keeps its status.');
    }

    public function testDryRunWritesNoBatchRun(): void
    {
        $this->allocationImports(2);

        $this->containerOrchestrator()->run(new ImportRequeueBatchOptions(dryRun: true));

        self::assertSame([], self::getContainer()->get(ImportBatchRunRepository::class)->findAll());
    }

    public function testFullRunDispatchesEveryImportAndClosesTheDispatchPhaseAtTheClockTime(): void
    {
        [$first, $second] = $this->allocationImports(2);
        $dispatched = [];

        $summary = $this->orchestrator($this->recordingBus($dispatched))->run(new ImportRequeueBatchOptions());

        self::assertSame(ImportDispatchExitCode::SUCCESS, $summary->exitCode);
        self::assertSame(2, $summary->dispatched);
        self::assertSame([$first, $second], array_map(static fn (ImportAllocationsMessage $message): int => $message->importId, $dispatched));
        // All runs of the batch can be followed as one in logs and Sentry (#2701).
        self::assertSame(['import-batch-'.$summary->runId, 'import-batch-'.$summary->runId], $this->correlationIds);
        $run = $this->reloadRun($summary->runId);
        self::assertSame(ImportBatchRunStatus::Finished, $run->getStatus());
        self::assertEquals($this->at(self::NOW), $run->getDispatchClosedAt());
        self::assertSame([ImportBatchRunItemStatus::Queued, ImportBatchRunItemStatus::Queued], $this->itemStatuses($run));
    }

    public function testADispatchFailureIsRecordedAndTheNextImportIsStillDispatched(): void
    {
        [$failing, $next] = $this->allocationImports(2);
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static function (object $message) use ($failing): Envelope {
            if ($message instanceof ImportAllocationsMessage && $message->importId === $failing) {
                throw new \RuntimeException('Simulated dispatch failure');
            }

            return new Envelope($message);
        });

        $summary = $this->orchestrator($bus)->run(new ImportRequeueBatchOptions());

        self::assertSame(ImportDispatchExitCode::FAILURE, $summary->exitCode);
        self::assertSame(1, $summary->failed);
        self::assertSame(1, $summary->dispatched);
        self::assertSame(['failed', 'dispatched'], array_map(static fn (ImportRequeueItemResult $result): string => $result->consoleStatus, $summary->results));
        $items = $this->reloadRun($summary->runId)->getItems()->toArray();
        self::assertSame([$failing, $next], array_map(static fn (ImportBatchRunItem $item): int => $item->getImportId(), $items));
        self::assertSame(ImportBatchRunItemStatus::DispatchFailed, $items[0]->getStatus());
        self::assertSame(sprintf('Failed to dispatch import job for Import #%d: Simulated dispatch failure', $failing), $items[0]->getErrorMessage());
    }

    public function testAClosureImportFailsInsteadOfBeingDispatchedAsAllocation(): void
    {
        $closure = $this->import(ImportType::CLOSURE);
        $allocation = $this->import(ImportType::ALLOCATION);
        $dispatched = [];

        $summary = $this->orchestrator($this->recordingBus($dispatched))->run(new ImportRequeueBatchOptions(onlyIds: [$closure, $allocation]));

        self::assertSame(ImportDispatchExitCode::FAILURE, $summary->exitCode);
        self::assertSame(1, $summary->failed);
        self::assertSame(1, $summary->dispatched);
        self::assertSame([$allocation], array_map(static fn (ImportAllocationsMessage $message): int => $message->importId, $dispatched));
    }

    public function testAStopRequestLeavesTheRunInterruptedAfterTheCurrentImport(): void
    {
        $this->allocationImports(2);
        $runControl = new ImportRequeueRunControl();
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static function (object $message) use ($runControl): Envelope {
            $runControl->requestStop(\SIGTERM);

            return new Envelope($message);
        });

        $summary = $this->orchestrator($bus)->run(new ImportRequeueBatchOptions(), $runControl);

        self::assertSame(ImportDispatchExitCode::CRITICAL, $summary->exitCode);
        self::assertTrue($summary->interrupted);
        self::assertSame(1, $summary->dispatched);
        $run = $this->reloadRun($summary->runId);
        self::assertSame(ImportBatchRunStatus::Interrupted, $run->getStatus());
        self::assertEquals($this->at(self::NOW), $run->getFinishedAt());
        self::assertSame([ImportBatchRunItemStatus::Queued], $this->itemStatuses($run), 'The dispatched item is not marked as interrupted.');
    }

    /**
     * @param \Closure(int): ImportRequeueBatchOptions $options
     */
    #[DataProvider('resumeProvider')]
    public function testResumeRetriesTheInterruptedItemAndContinuesWithTheNextImport(\Closure $options): void
    {
        [$first, $second] = $this->allocationImports(2);
        $run = $this->persistRun(ImportBatchRunStatus::Interrupted, $first, attempts: 1, lastStatus: ImportBatchRunItemStatus::Running);
        $dispatched = [];

        $summary = $this->orchestrator($this->recordingBus($dispatched))->run($options((int) $run->getId()));

        self::assertSame(ImportDispatchExitCode::SUCCESS, $summary->exitCode);
        self::assertSame($run->getId(), $summary->runId);
        self::assertSame([$first, $second], array_map(static fn (ImportAllocationsMessage $message): int => $message->importId, $dispatched));
        $items = $this->reloadRun($summary->runId)->getItems()->toArray();
        self::assertSame([$first, $second], array_map(static fn (ImportBatchRunItem $item): int => $item->getImportId(), $items), 'The interrupted item is reused, not added again.');
        self::assertSame(2, $items[0]->getAttemptCount());
    }

    /**
     * @return iterable<string, array{\Closure(int): ImportRequeueBatchOptions}>
     */
    public static function resumeProvider(): iterable
    {
        yield 'latest incomplete run' => [static fn (int $runId): ImportRequeueBatchOptions => new ImportRequeueBatchOptions(resume: true)];
        yield 'run by id' => [static fn (int $runId): ImportRequeueBatchOptions => new ImportRequeueBatchOptions(runId: $runId)];
    }

    public function testResumeAfterAQueuedItemContinuesWithTheNextImport(): void
    {
        [$first, $second] = $this->allocationImports(2);
        $this->persistRun(ImportBatchRunStatus::Running, $first, attempts: 1, lastStatus: ImportBatchRunItemStatus::Queued);
        $dispatched = [];

        $summary = $this->orchestrator($this->recordingBus($dispatched))->run(new ImportRequeueBatchOptions(resume: true));

        self::assertSame(1, $summary->dispatched);
        self::assertSame([$second], array_map(static fn (ImportAllocationsMessage $message): int => $message->importId, $dispatched));
    }

    public function testExhaustedRetriesSkipTheItemAndFailTheRun(): void
    {
        [$import] = $this->allocationImports(1);
        $run = $this->persistRun(ImportBatchRunStatus::Failed, $import, attempts: 3, lastStatus: ImportBatchRunItemStatus::DispatchFailed);

        $summary = $this->containerOrchestrator()->run(new ImportRequeueBatchOptions(resume: true, maxRetriesPerImport: 3));

        self::assertSame(ImportDispatchExitCode::CRITICAL, $summary->exitCode);
        self::assertTrue($summary->maxRetriesExceeded);
        self::assertSame(1, $summary->skipped);
        $run = $this->reloadRun($run->getId());
        self::assertSame(ImportBatchRunStatus::Failed, $run->getStatus());
        self::assertEquals($this->at(self::NOW), $run->getFinishedAt());
        $item = $run->getLastItem();
        self::assertInstanceOf(ImportBatchRunItem::class, $item);
        self::assertSame(ImportBatchRunItemStatus::Skipped, $item->getStatus());
        self::assertSame(sprintf('Max retries (3) exceeded for import #%d', $import), $item->getErrorMessage());
    }

    private function containerOrchestrator(): ImportRequeueBatchOrchestrator
    {
        return self::getContainer()->get(ImportRequeueBatchOrchestrator::class);
    }

    private function orchestrator(MessageBusInterface $bus): ImportRequeueBatchOrchestrator
    {
        $container = self::getContainer();

        return new ImportRequeueBatchOrchestrator(
            $container->get(ImportRepository::class),
            $container->get(ImportBatchRunRepository::class),
            new ImportAllocationsDispatcher(
                $container->get(ImportRepository::class),
                $bus,
                $container->get(TokenStorageInterface::class),
                $container->get(ImportRunLifecycle::class),
            ),
            new ImportRequeueResumeResolver(),
            $container->get(ImportBatchCompletion::class),
            $container->get(ImportFileStorage::class),
            $this->clock,
        );
    }

    /**
     * @param list<object> $dispatched
     */
    private function recordingBus(array &$dispatched): MessageBusInterface
    {
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (object $message, array $stamps = []) use (&$dispatched): Envelope {
            $dispatched[] = $message;
            $envelope = new Envelope($message, $stamps);
            $this->correlationIds[] = $envelope->last(CorrelationStamp::class)?->getId();

            return $envelope;
        });

        return $bus;
    }

    /**
     * @return list<int>
     */
    private function allocationImports(int $count): array
    {
        $ids = [];
        for ($i = 0; $i < $count; ++$i) {
            $ids[] = $this->import(ImportType::ALLOCATION);
        }

        return $ids;
    }

    private function import(ImportType $type, ?string $filePath = null): int
    {
        return (int) ImportFactory::createOne([
            'hospital' => $this->hospital,
            'createdBy' => $this->creator,
            'type' => $type,
            'filePath' => $filePath ?? $this->sourceFile,
        ])->getId();
    }

    /**
     * One stored source file shared by the imports of a test, so the requeue does not skip them (#2545).
     */
    private function storeSourceFile(): string
    {
        $importsBaseDir = (string) self::getContainer()->getParameter('app.imports_base_dir');
        $projectDir = (string) self::getContainer()->getParameter('kernel.project_dir');
        $this->sourceDir = $importsBaseDir.'/_tests/'.(getenv('TEST_TOKEN') ?: '0').'/'.bin2hex(random_bytes(4));
        new Filesystem()->mkdir($this->sourceDir, 0775);
        file_put_contents($this->sourceDir.'/source.csv', "a;b\n");

        return ltrim(substr($this->sourceDir.'/source.csv', \strlen($projectDir)), '/');
    }

    private function persistRun(ImportBatchRunStatus $status, int $importId, int $attempts, ImportBatchRunItemStatus $lastStatus): ImportBatchRun
    {
        $item = new ImportBatchRunItem($importId);
        for ($i = 0; $i < $attempts; ++$i) {
            $item->markRunning();
        }
        $item->setStatus($lastStatus);
        $run = new ImportBatchRun([]);
        $run->addItem($item);
        $run->setStatus($status);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($run);
        $entityManager->flush();

        return $run;
    }

    private function reloadRun(?int $runId): ImportBatchRun
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        $run = $entityManager->find(ImportBatchRun::class, $runId);
        self::assertInstanceOf(ImportBatchRun::class, $run);

        return $run;
    }

    /**
     * @return list<ImportBatchRunItemStatus>
     */
    private function itemStatuses(ImportBatchRun $run): array
    {
        return array_values(array_map(static fn (ImportBatchRunItem $item): ImportBatchRunItemStatus => $item->getStatus(), $run->getItems()->toArray()));
    }

    private function at(string $time): \DateTimeImmutable
    {
        return new \DateTimeImmutable($time, new \DateTimeZone('Europe/Berlin'));
    }
}
