<?php

declare(strict_types=1);

namespace App\Tests\Import\Integration\Application\Service;

use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Application\Contracts\ImportLookupInterface;
use App\Import\Application\Contracts\ImportTypeWorkflowDispatcherInterface;
use App\Import\Application\Contracts\ImportWorkflowDispatcherInterface;
use App\Import\Application\Exception\ImportNotFoundException;
use App\Import\Application\Exception\UnsupportedImportTypeException;
use App\Import\Application\Service\ImportStartDispatcher;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Entity\ImportBatchRunItem;
use App\Import\Domain\Enum\ImportRunTrigger;
use App\Import\Domain\Enum\ImportType;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;

final class ImportStartDispatcherTest extends DatabaseKernelTestCase
{
    private RecordingWorkflowDispatcher $allocations;
    private RecordingWorkflowDispatcher $closures;
    private RecordingEncounterDispatcher $encounters;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->allocations = new RecordingWorkflowDispatcher();
        $this->closures = new RecordingWorkflowDispatcher();
        $this->encounters = new RecordingEncounterDispatcher();
    }

    public function testAllocationImportDelegatesOnlyToAllocationDispatcher(): void
    {
        $importId = $this->createImport(ImportType::ALLOCATION);

        $type = $this->dispatcher()->dispatch($importId);

        self::assertSame(ImportType::ALLOCATION, $type);
        self::assertSame([[$importId, ImportRunTrigger::Console, null]], $this->allocations->calls);
        self::assertSame([], $this->closures->calls);
        self::assertSame([], $this->encounters->calls);
    }

    public function testClosureImportDelegatesOnlyToClosureDispatcher(): void
    {
        $importId = $this->createImport(ImportType::CLOSURE);

        $type = $this->dispatcher()->dispatch($importId);

        self::assertSame(ImportType::CLOSURE, $type);
        self::assertSame([], $this->allocations->calls);
        self::assertSame([[$importId, ImportRunTrigger::Console, null]], $this->closures->calls);
        self::assertSame([], $this->encounters->calls);
    }

    public function testTriggerAndInitiatorArePassedToTheWorkflowDispatcher(): void
    {
        $importId = $this->createImport(ImportType::ALLOCATION);

        $this->dispatcher()->dispatch($importId, 5, ImportRunTrigger::Reprocess);

        self::assertSame([[$importId, ImportRunTrigger::Reprocess, 5]], $this->allocations->calls);
        self::assertSame([], $this->closures->calls);
    }

    public function testEncounterImportDelegatesToTheTaggedDispatcherOfItsType(): void
    {
        $importId = $this->createImport(ImportType::ENCOUNTER);

        $type = $this->dispatcher()->dispatch($importId, 3, ImportRunTrigger::Reprocess);

        self::assertSame(ImportType::ENCOUNTER, $type);
        self::assertSame([[$importId, ImportRunTrigger::Reprocess, 3]], $this->encounters->calls);
        self::assertSame([], $this->allocations->calls);
        self::assertSame([], $this->closures->calls);
    }

    public function testMissingImportThrowsNotFoundWithoutDispatching(): void
    {
        $dispatcher = $this->dispatcher();

        try {
            $dispatcher->dispatch(2_147_483_647);
            self::fail('Expected an ImportNotFoundException.');
        } catch (ImportNotFoundException $e) {
            self::assertSame('No Import found with ID 2147483647', $e->getMessage());
        }

        self::assertSame([], $this->allocations->calls);
        self::assertSame([], $this->closures->calls);
        self::assertSame([], $this->encounters->calls);
    }

    public function testImportWithoutTypeThrowsUnsupportedImportTypeWithoutDispatching(): void
    {
        $importId = $this->createImport(ImportType::ALLOCATION);
        // The column is not nullable; only an entity loaded before its type was set has none.
        $import = self::getContainer()->get(EntityManagerInterface::class)->find(Import::class, $importId);
        new \ReflectionProperty(Import::class, 'type')->setValue($import, null);
        $dispatcher = $this->dispatcher();

        try {
            $dispatcher->dispatch($importId);
            self::fail('Expected an UnsupportedImportTypeException.');
        } catch (UnsupportedImportTypeException $e) {
            self::assertSame(\sprintf('Import #%d has no type and cannot be started.', $importId), $e->getMessage());
        }

        self::assertSame([], $this->allocations->calls);
        self::assertSame([], $this->closures->calls);
        self::assertSame([], $this->encounters->calls);
    }

    public function testTypeWithoutRegisteredDispatcherThrowsUnsupportedImportType(): void
    {
        $importId = $this->createImport(ImportType::ENCOUNTER);
        $dispatcher = new ImportStartDispatcher(
            self::getContainer()->get(ImportLookupInterface::class),
            $this->allocations,
            $this->closures,
        );

        $this->expectException(UnsupportedImportTypeException::class);
        $this->expectExceptionMessageIsOrContains(\sprintf('Import #%d has type "Encounter", but no workflow dispatcher is registered for it.', $importId));

        $dispatcher->dispatch($importId);
    }

    private function dispatcher(): ImportStartDispatcher
    {
        return new ImportStartDispatcher(
            self::getContainer()->get(ImportLookupInterface::class),
            $this->allocations,
            $this->closures,
            [$this->encounters],
        );
    }

    private function createImport(ImportType $type): int
    {
        $state = StateFactory::createOne();
        $import = ImportFactory::createOne([
            'hospital' => HospitalFactory::createOne([
                'state' => $state,
                'dispatchArea' => DispatchAreaFactory::createOne(['state' => $state]),
            ]),
            'createdBy' => UserFactory::createOne(),
            'type' => $type,
        ]);

        return (int) $import->getId();
    }
}

final class RecordingWorkflowDispatcher implements ImportWorkflowDispatcherInterface
{
    /** @var list<array{int, ImportRunTrigger, int|null}> */
    public array $calls = [];

    #[\Override]
    public function dispatch(int $importId, ImportRunTrigger $trigger, ?int $initiatedByUserId = null, ?ImportBatchRunItem $batchRunItem = null): void
    {
        $this->calls[] = [$importId, $trigger, $initiatedByUserId];
    }
}

final class RecordingEncounterDispatcher implements ImportTypeWorkflowDispatcherInterface
{
    /** @var list<array{int, ImportRunTrigger, int|null}> */
    public array $calls = [];

    #[\Override]
    public static function importType(): ImportType
    {
        return ImportType::ENCOUNTER;
    }

    #[\Override]
    public function dispatch(int $importId, ImportRunTrigger $trigger, ?int $initiatedByUserId = null, ?ImportBatchRunItem $batchRunItem = null): void
    {
        $this->calls[] = [$importId, $trigger, $initiatedByUserId];
    }
}
