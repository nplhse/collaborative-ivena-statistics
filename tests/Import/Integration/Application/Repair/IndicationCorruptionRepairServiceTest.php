<?php

declare(strict_types=1);

namespace App\Tests\Import\Integration\Application\Repair;

use App\Allocation\Application\Indication\IndicationRawMergeAction;
use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Enum\IndicationRawReviewStatus;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\IndicationNormalizedFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Application\DTO\ImportRequeueBatchSummary;
use App\Import\Application\DTO\ImportRequeueItemResult;
use App\Import\Application\Repair\IndicationCorruptionRepairResult;
use App\Import\Application\Repair\IndicationCorruptionRepairService;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Entity\ImportReject;
use App\Import\Domain\Enum\ImportType;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\Tests\Support\Import\TestImportStorage;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;

/**
 * The merge rules live in IndicationRawCorruptionMergeServiceTest and the discovery rules in
 * QuoteBrokenImportDiscoveryServiceTest; this test covers how the service combines them with the requeue.
 * Requeue runs are dry runs, so no message is dispatched.
 */
final class IndicationCorruptionRepairServiceTest extends DatabaseKernelTestCase
{
    private const string SINCE = '2025-05-01 00:00:00';

    /** @var list<string> */
    private array $sourceFiles = [];

    private User $creator;
    private Hospital $hospital;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->creator = UserFactory::createOne();
        $state = StateFactory::createOne();
        $this->hospital = HospitalFactory::createOne([
            'state' => $state,
            'dispatchArea' => DispatchAreaFactory::createOne(['state' => $state]),
        ]);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->sourceFiles);

        parent::tearDown();
    }

    public function testADryRunReportsAStubMergeWithoutRemovingTheStub(): void
    {
        IndicationRawFactory::createOne(['code' => 299, 'name' => 'Gefäßchirurgischer Notfall, sonstiger', 'hash' => 'svc-intact', 'reviewStatus' => IndicationRawReviewStatus::Matched]);
        IndicationRawFactory::createOne(['code' => 299, 'name' => 'ßchirurgischer Notfall, sonstiger', 'hash' => 'svc-stub', 'reviewStatus' => IndicationRawReviewStatus::Unreviewed]);

        $result = $this->repair(dryRun: true, skipMerge: false, skipRequeue: true);

        self::assertSame(['stub'], $this->actionTypes($result));
        self::assertSame('ßchirurgischer Notfall, sonstiger', $result->merge->actions[0]->beforeName);
        self::assertNotFalse(self::getContainer()->get(Connection::class)->fetchOne("SELECT id FROM indication_raw WHERE hash = 'svc-stub'"));
        self::assertNull($result->requeue);
        self::assertSame(0, $result->projectionsRebuilt);
    }

    public function testADryRunRestoresAStubFromTheCatalogWithoutSurvivor(): void
    {
        IndicationNormalizedFactory::createOne(['code' => 299, 'name' => 'Gefäßchirurgischer Notfall, sonstiger']);
        IndicationRawFactory::createOne(['code' => 299, 'name' => 'ßchirurgischer Notfall, sonstiger', 'hash' => 'svc-catalog-stub', 'reviewStatus' => IndicationRawReviewStatus::Unreviewed]);

        $result = $this->repair(dryRun: true, skipMerge: false, skipRequeue: true);

        self::assertSame(['stub_restore'], $this->actionTypes($result));
        self::assertNull($result->merge->actions[0]->survivorId);
        self::assertSame('ßchirurgischer Notfall, sonstiger', $result->merge->actions[0]->beforeName);
    }

    public function testOnlyQuoteBrokenImportsWithASourceFileAreRequeued(): void
    {
        $ready = $this->import('ready.csv');
        $missing = $this->import(null);
        $this->import('unrelated.csv');
        $this->quoteReject($ready);
        $this->quoteReject($missing);

        $result = $this->repair(dryRun: true, skipMerge: true, skipRequeue: false);

        self::assertSame([], $result->merge->actions);
        self::assertSame([$ready->getId()], $this->requeuedImportIds($result));
    }

    public function testWithoutQuoteBrokenImportsNothingIsRequeued(): void
    {
        $this->import('unrelated.csv');

        $result = $this->repair(dryRun: true, skipMerge: true, skipRequeue: false);

        self::assertInstanceOf(ImportRequeueBatchSummary::class, $result->requeue);
        self::assertSame(0, $result->requeue->wouldDispatch);
        self::assertSame([], $result->requeue->results);
    }

    public function testSinceLeavesOutOlderImportsFromTheRequeue(): void
    {
        $old = $this->import('old.csv', createdAt: '2024-01-01 10:00:00');
        $new = $this->import('new.csv', createdAt: '2025-06-02 10:00:00');
        $this->quoteReject($old);
        $this->quoteReject($new);

        $result = $this->repair(dryRun: true, skipMerge: true, skipRequeue: false);

        self::assertSame([$new->getId()], $this->requeuedImportIds($result));
    }

    public function testOnlyImportIdLimitsTheRequeueToThatImport(): void
    {
        $included = $this->import('included.csv');
        $excluded = $this->import('excluded.csv');
        $this->quoteReject($included);
        $this->quoteReject($excluded);

        $result = $this->repair(dryRun: true, skipMerge: true, skipRequeue: false, onlyImportId: $included->getId());

        self::assertSame([$included->getId()], $this->requeuedImportIds($result));
    }

    private function repair(bool $dryRun, bool $skipMerge, bool $skipRequeue, ?int $onlyImportId = null): IndicationCorruptionRepairResult
    {
        return self::getContainer()->get(IndicationCorruptionRepairService::class)->run(
            dryRun: $dryRun,
            skipMerge: $skipMerge,
            skipRequeue: $skipRequeue,
            skipProjection: false,
            since: new \DateTimeImmutable(self::SINCE),
            onlyImportId: $onlyImportId,
        );
    }

    /**
     * @return list<string>
     */
    private function actionTypes(IndicationCorruptionRepairResult $result): array
    {
        return array_map(static fn (IndicationRawMergeAction $action): string => $action->type, $result->merge->actions);
    }

    /**
     * @return list<int>
     */
    private function requeuedImportIds(IndicationCorruptionRepairResult $result): array
    {
        self::assertInstanceOf(ImportRequeueBatchSummary::class, $result->requeue);

        return array_map(static fn (ImportRequeueItemResult $item): int => $item->importId, $result->requeue->results);
    }

    /**
     * @param string|null $sourceFile basename of a source file written under the imports base directory; null for a missing file
     */
    private function import(?string $sourceFile, string $createdAt = '2025-06-02 10:00:00'): Import
    {
        $storedPath = TestImportStorage::storedPath(self::getContainer(), 'repair-service-test-'.($sourceFile ?? 'missing.csv'));
        if (null !== $sourceFile) {
            $absolute = Path::join((string) self::getContainer()->getParameter('kernel.project_dir'), $storedPath);
            new Filesystem()->dumpFile($absolute, "\"a\";\"b\"\n\"1\";\"2\"\n");
            $this->sourceFiles[] = $absolute;
        }

        return ImportFactory::createOne([
            'hospital' => $this->hospital,
            'createdBy' => $this->creator,
            'type' => ImportType::ALLOCATION,
            'filePath' => $storedPath,
            'createdAt' => new \DateTimeImmutable($createdAt),
        ]);
    }

    private function quoteReject(Import $import): void
    {
        $reject = new ImportReject();
        $reject->setImport($import);
        $reject->setLineNumber(2);
        $reject->setMessages(['createdAt: not a valid datetime', 'mciId should not be blank']);
        $reject->setRow(['pzc' => '332731', 'pzc_und_text' => '', 'manv' => 'Leitstelle Kassel (Disponent5)']);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($reject);
        $entityManager->flush();
    }
}
