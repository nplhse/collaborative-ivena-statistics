<?php

declare(strict_types=1);

namespace App\Tests\Import\Integration\Application\Service;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Application\DTO\ImportBulkSkipReason;
use App\Import\Application\Message\ImportAllocationsMessage;
use App\Import\Application\Service\ImportBulkReprocessService;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Entity\ImportBatchRun;
use App\Import\Domain\Entity\ImportRun;
use App\Import\Domain\Enum\ImportRunTrigger;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Import\Infrastructure\Repository\ImportBatchRunRepository;
use App\Import\Infrastructure\Repository\ImportRunRepository;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\CorrelationStamp;

use function Zenstruck\Foundry\Persistence\flush_after;

final class ImportBulkReprocessServiceTest extends DatabaseKernelTestCase
{
    /** @var list<string> */
    private array $storedFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->storedFiles as $file) {
            @unlink($file);
            @rmdir(\dirname($file));
        }
        $this->storedFiles = [];

        parent::tearDown();
    }

    public function testQueuesEligibleImportsAsOneBatchAndReportsTheOthers(): void
    {
        [$owner, $hospital, $first, $second, $running, $foreign, $withoutFile, $withoutImportPermission] = flush_after(function (): array {
            $owner = $this->participant();
            $hospital = $this->hospital($owner);

            return [
                $owner,
                $hospital,
                $this->import($owner, $hospital, 'first'),
                $this->import($owner, $hospital, 'second'),
                $this->import($owner, $hospital, 'running', ImportStatus::RUNNING),
                $this->import($this->participant(), $this->hospital($this->participant()), 'foreign'),
                $this->import($owner, $hospital, 'no file', filePath: 'var/imports/_tests/missing.csv'),
                $this->import($this->participant(), $hospital, 'without import permission'),
            ];
        });

        $result = $this->service()->reprocess(
            [(int) $first->getId(), (int) $running->getId(), (int) $foreign->getId(), (int) $withoutFile->getId(), (int) $withoutImportPermission->getId(), (int) $second->getId(), 2_000_000_000],
            $owner->getId(),
            static fn (Import $import): bool => $import->getHospital()?->getId() === $hospital->getId(),
            fn (Import $import): bool => \in_array($import->getId(), [$first->getId(), $second->getId(), $running->getId()], true),
        );

        self::assertSame(2, $result->handled);
        self::assertSame([
            ImportBulkSkipReason::Busy->value => 1,
            ImportBulkSkipReason::Forbidden->value => 2,
            ImportBulkSkipReason::SourceMissing->value => 1,
            ImportBulkSkipReason::MissingImportPermission->value => 1,
        ], $result->skipped);
        self::assertNotNull($result->batchRunId);
        $batch = self::getContainer()->get(ImportBatchRunRepository::class)->find($result->batchRunId);
        self::assertInstanceOf(ImportBatchRun::class, $batch);
        self::assertSame(ImportBatchRun::SOURCE_UI, $batch->getOptions()['source']);
        self::assertSame($owner->getId(), $batch->getInitiatedByUserId());
        self::assertNotNull($batch->getDispatchClosedAt());
        // One run per queued import, processed synchronously in the test environment.
        self::assertSame([
            'first' => [[ImportRunTrigger::BulkReprocess, true]],
            'second' => [[ImportRunTrigger::BulkReprocess, true]],
            'running' => [],
        ], [
            'first' => $this->runs($first),
            'second' => $this->runs($second),
            'running' => $this->runs($running),
        ], 'a running import is not queued again');
        // Both runs finished during the dispatch phase; closing it finished the batch with one summary and no
        // notification per run. The sample rows do not match the test hospital, so both runs fail on the
        // rejection ratio and the summary is the high-priority variant.
        self::assertSame(['import.batch_failed'], $this->notificationTypes($owner));
        self::assertSame('{"batch":'.$result->batchRunId.'}', $this->connection()->fetchOne(
            "SELECT action_parameters FROM notification WHERE recipient_id = ? AND type = 'import.batch_failed'",
            [$owner->getId()],
        ));
    }

    public function testNothingEligibleCreatesNoBatch(): void
    {
        $owner = $this->participant();
        $import = $this->import($owner, $this->hospital($owner), 'busy', ImportStatus::PENDING);

        $result = $this->service()->reprocess([(int) $import->getId()], $owner->getId(), static fn (): bool => true, static fn (): bool => true);

        self::assertSame(0, $result->handled);
        self::assertSame([ImportBulkSkipReason::Busy->value => 1], $result->skipped);
        self::assertNull($result->batchRunId);
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM import_batch_run'));
    }

    public function testAFailedDispatchOnlySkipsThatImport(): void
    {
        // Replaced before any data is written: creating imports already uses the bus (My Hospitals cache warming).
        $bus = $this->busFailingForOneImport();
        self::getContainer()->set(MessageBusInterface::class, $bus);
        [$owner, $queued, $failing] = flush_after(function (): array {
            $owner = $this->participant();
            $hospital = $this->hospital($owner);

            return [$owner, $this->import($owner, $hospital, 'queued'), $this->import($owner, $hospital, 'failing')];
        });
        $failingId = (int) $failing->getId();
        $bus->failingId = $failingId;

        $result = $this->service()->reprocess([$failingId, (int) $queued->getId()], $owner->getId(), static fn (): bool => true, static fn (): bool => true);

        self::assertSame(1, $result->handled);
        self::assertSame([ImportBulkSkipReason::DispatchFailed->value => 1], $result->skipped);
        self::assertSame(
            ['dispatch_failed', 'queued'],
            $this->connection()->fetchFirstColumn('SELECT status FROM import_batch_run_item WHERE run_id = ? ORDER BY id', [$result->batchRunId]),
        );
        self::assertNull(
            $this->connection()->fetchOne('SELECT processing_finished_at FROM import_batch_run WHERE id = ?', [$result->batchRunId]),
            'the queued run is still open, so the batch is not finished',
        );
    }

    public function testAllRunsOfTheBatchShareTheBatchCorrelationId(): void
    {
        $bus = $this->busFailingForOneImport();
        self::getContainer()->set(MessageBusInterface::class, $bus);
        [$owner, $first, $second] = flush_after(function (): array {
            $owner = $this->participant();
            $hospital = $this->hospital($owner);

            return [$owner, $this->import($owner, $hospital, 'first'), $this->import($owner, $hospital, 'second')];
        });

        $result = $this->service()->reprocess([(int) $first->getId(), (int) $second->getId()], $owner->getId(), static fn (): bool => true, static fn (): bool => true);

        self::assertSame(2, $result->handled);
        self::assertSame(['import-batch-'.$result->batchRunId, 'import-batch-'.$result->batchRunId], $bus->correlationIds);
    }

    public function testUiBatchesAreNotResumedFromTheConsole(): void
    {
        $repository = self::getContainer()->get(ImportBatchRunRepository::class);
        $console = new ImportBatchRun(['initiatedByUserId' => null]);
        $ui = new ImportBatchRun(['source' => ImportBatchRun::SOURCE_UI]);
        $repository->save($console);
        $repository->save($ui);
        $repository->flush();

        self::assertSame($console->getId(), $repository->findLatestIncomplete()?->getId());
    }

    /**
     * Throws for the allocation message of `failingId`; every other message passes. Records the correlation ids of the allocation messages.
     */
    private function busFailingForOneImport(): object
    {
        return new class implements MessageBusInterface {
            public ?int $failingId = null;

            /** @var list<string|null> correlation ids of the queued import runs */
            public array $correlationIds = [];

            public function dispatch(object $message, array $stamps = []): Envelope
            {
                if ($message instanceof ImportAllocationsMessage && $message->importId === $this->failingId) {
                    throw new \RuntimeException('bus down');
                }

                $envelope = new Envelope($message, $stamps);
                if ($message instanceof ImportAllocationsMessage) {
                    $this->correlationIds[] = $envelope->last(CorrelationStamp::class)?->getId();
                }

                return $envelope;
            }
        };
    }

    /**
     * @return list<array{ImportRunTrigger, bool}>
     */
    private function runs(Import $import): array
    {
        return array_map(
            static fn (ImportRun $run): array => [$run->getTrigger(), $run->isFinished()],
            self::getContainer()->get(ImportRunRepository::class)->findByImportId((int) $import->getId()),
        );
    }

    private function service(): ImportBulkReprocessService
    {
        return self::getContainer()->get(ImportBulkReprocessService::class);
    }

    private function participant(): User
    {
        return UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
    }

    private function hospital(User $owner): Hospital
    {
        $state = StateFactory::createOne();

        return HospitalFactory::createOne([
            'owner' => $owner,
            'createdBy' => $owner,
            'state' => $state,
            'dispatchArea' => DispatchAreaFactory::createOne(['state' => $state]),
        ]);
    }

    private function import(User $creator, Hospital $hospital, string $name, ImportStatus $status = ImportStatus::COMPLETED, ?string $filePath = null): Import
    {
        return ImportFactory::createOne([
            'name' => $name,
            'hospital' => $hospital,
            'createdBy' => $creator,
            'type' => ImportType::ALLOCATION,
            'status' => $status,
            'filePath' => $filePath ?? $this->storedSourceFile(),
            'runCount' => 1,
        ]);
    }

    private function storedSourceFile(): string
    {
        $importsBaseDir = (string) self::getContainer()->getParameter('app.imports_base_dir');
        $projectDir = (string) self::getContainer()->getParameter('kernel.project_dir');
        $absolutePath = $importsBaseDir.'/_tests/'.(getenv('TEST_TOKEN') ?: '0').'/'.bin2hex(random_bytes(4)).'/allocation_import_sample.csv';
        new Filesystem()->copy(\dirname(__DIR__, 3).'/Fixtures/allocation_import_sample.csv', $absolutePath);
        $this->storedFiles[] = $absolutePath;

        return ltrim(substr($absolutePath, \strlen($projectDir)), '/');
    }

    /**
     * @return list<string>
     */
    private function notificationTypes(User $user): array
    {
        return array_map(strval(...), $this->connection()->fetchFirstColumn('SELECT type FROM notification WHERE recipient_id = ? ORDER BY type', [$user->getId()]));
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
