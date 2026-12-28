<?php

declare(strict_types=1);

namespace App\Tests\Import\Integration\Application\Service;

use App\Allocation\Domain\Enum\AllocationUrgency;
use App\Allocation\Infrastructure\Factory\AllocationFactory;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\IndicationNormalizedFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Application\Contracts\ImportLookupInterface;
use App\Import\Application\Contracts\ImportSourceRangeReaderInterface;
use App\Import\Application\ExportPeriod\ExportPeriod;
use App\Import\Application\Service\ImportExportPeriodDeriver;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportExportPeriodSource;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Statistics\Application\Contract\ClosureRebuildRequestInterface;
use App\Statistics\ClosureAnalytics\Infrastructure\Query\ClosureCoverageQuery;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(ImportExportPeriodDeriver::class)]
final class ImportExportPeriodDeriverTest extends DatabaseKernelTestCase
{
    protected function setUp(): void
    {
        self::bootKernel();
    }

    public function testAppliesTheMonthsCoveredByTheAllocationRange(): void
    {
        $ranges = $this->createStub(ImportSourceRangeReaderInterface::class);
        $ranges->method('allocationRange')->willReturn([
            new \DateTimeImmutable('2026-03-01 00:10:00'),
            new \DateTimeImmutable('2026-03-31 22:00:00'),
        ]);
        $import = $this->import(ImportType::ALLOCATION);

        $changed = $this->deriver($ranges)->apply($import);

        self::assertTrue($changed);
        self::assertSame('2026-03-01 00:00', $import->getExportStartsAt()?->format('Y-m-d H:i'));
        self::assertSame('2026-04-01 00:00', $import->getExportEndsAt()?->format('Y-m-d H:i'));
    }

    public function testClosurePeriodUsesStoredAllocationPeriodsOfTheHospital(): void
    {
        $import = $this->import(ImportType::CLOSURE);
        $hospitalId = $import->getHospital()?->getId();
        $ranges = $this->createStub(ImportSourceRangeReaderInterface::class);
        $ranges->method('closureRange')->willReturn([
            new \DateTimeImmutable('2026-03-04 08:00:00'),
            new \DateTimeImmutable('2026-03-30 12:00:00'),
        ]);
        // Only the hospital of the import has a stored allocation period (March).
        $ranges->method('allocationExportPeriods')->willReturnCallback(static fn (int $id): array => $id === $hospitalId
            ? [new ExportPeriod(new \DateTimeImmutable('2026-03-01'), new \DateTimeImmutable('2026-04-01'))]
            : []);

        $period = $this->deriver($ranges)->derive($import);

        self::assertNotNull($period);
        self::assertSame('2026-03-01', $period->startsAt->format('Y-m-d'));
        self::assertSame('2026-04-01', $period->endsAt->format('Y-m-d'));
    }

    public function testExplicitAllocationPeriodsOverrideStoredOnes(): void
    {
        $ranges = $this->createStub(ImportSourceRangeReaderInterface::class);
        $ranges->method('closureRange')->willReturn([
            new \DateTimeImmutable('2026-03-04 08:00:00'),
            new \DateTimeImmutable('2026-03-30 12:00:00'),
        ]);
        // The stored period (March) would widen the result to 2026-03-01 – 2026-04-01.
        $ranges->method('allocationExportPeriods')->willReturn([
            new ExportPeriod(new \DateTimeImmutable('2026-03-01'), new \DateTimeImmutable('2026-04-01')),
        ]);

        $period = $this->deriver($ranges)->derive($this->import(ImportType::CLOSURE), []);

        self::assertNotNull($period);
        self::assertSame('2026-03-04', $period->startsAt->format('Y-m-d'));
        self::assertSame('2026-03-31', $period->endsAt->format('Y-m-d'));
    }

    public function testDerivesAllocationAndClosurePeriodsAndExposesThemAsCoverage(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        $seed = $this->seed($connection);
        $deriver = self::getContainer()->get(ImportExportPeriodDeriver::class);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $coverage = self::getContainer()->get(ClosureCoverageQuery::class);

        $beforeDerivation = $coverage->allocations($seed['hospitalId']);
        self::assertNull($beforeDerivation, 'Not derived yet: legacy fallback.');

        $allocationImport = $entityManager->find(Import::class, $seed['allocationImportId']);
        self::assertInstanceOf(Import::class, $allocationImport);
        self::assertTrue($deriver->apply($allocationImport));
        $entityManager->flush();

        $deriver->refreshClosureImports($seed['hospitalId']);
        $entityManager->clear();

        $allocationImport = $entityManager->find(Import::class, $seed['allocationImportId']);
        $closureImport = $entityManager->find(Import::class, $seed['closureImportId']);
        self::assertInstanceOf(Import::class, $allocationImport);
        self::assertInstanceOf(Import::class, $closureImport);
        self::assertSame('2026-03-01 00:00', $allocationImport->getExportStartsAt()?->format('Y-m-d H:i'));
        self::assertSame('2026-04-01 00:00', $allocationImport->getExportEndsAt()?->format('Y-m-d H:i'));
        self::assertSame(ImportExportPeriodSource::DERIVED, $closureImport->getExportPeriodSource());
        self::assertSame('2026-03-01 00:00', $closureImport->getExportStartsAt()?->format('Y-m-d H:i'), 'Widened to the month covered by allocations.');
        self::assertSame('2026-04-01 00:00', $closureImport->getExportEndsAt()?->format('Y-m-d H:i'));

        $allocations = $coverage->allocations($seed['hospitalId']);
        self::assertNotNull($allocations);
        self::assertTrue($allocations->covers(new \DateTimeImmutable('2026-03-01'), new \DateTimeImmutable('2026-04-01')));
        self::assertNotNull($coverage->closures($seed['hospitalId']));
        self::assertSame(
            1,
            (int) $connection->fetchOne("SELECT COUNT(*) FROM closure_rebuild_request WHERE kind = 'analysis' AND hospital_id = :hospital", ['hospital' => $seed['hospitalId']]),
        );
    }

    private function deriver(ImportSourceRangeReaderInterface $ranges): ImportExportPeriodDeriver
    {
        return new ImportExportPeriodDeriver(
            $ranges,
            self::getContainer()->get(EntityManagerInterface::class),
            self::getContainer()->get(ImportLookupInterface::class),
            $this->createStub(ClosureRebuildRequestInterface::class),
        );
    }

    private function import(ImportType $type): Import
    {
        $user = UserFactory::createOne();
        $state = StateFactory::createOne();

        return ImportFactory::createOne([
            'hospital' => HospitalFactory::createOne(['state' => $state, 'dispatchArea' => DispatchAreaFactory::createOne(['state' => $state]), 'owner' => $user, 'createdBy' => $user]),
            'createdBy' => $user,
            'type' => $type,
            'status' => ImportStatus::COMPLETED,
        ]);
    }

    /**
     * @return array{hospitalId: int, allocationImportId: int, closureImportId: int}
     */
    private function seed(Connection $connection): array
    {
        $user = UserFactory::createOne();
        $state = StateFactory::createOne();
        $dispatch = DispatchAreaFactory::createOne(['state' => $state]);
        $hospital = HospitalFactory::createOne(['state' => $state, 'dispatchArea' => $dispatch, 'owner' => $user, 'createdBy' => $user]);
        $speciality = SpecialityFactory::createOne();
        $department = DepartmentFactory::createOne();
        AssignmentFactory::createOne();
        IndicationRawFactory::createOne(['code' => random_int(900, 999)]);
        IndicationNormalizedFactory::createOne();
        $allocationImport = ImportFactory::createOne([
            'hospital' => $hospital,
            'createdBy' => $user,
            'type' => ImportType::ALLOCATION,
            'status' => ImportStatus::COMPLETED,
        ]);
        $closureImport = ImportFactory::createOne([
            'hospital' => $hospital,
            'createdBy' => $user,
            'type' => ImportType::CLOSURE,
            'status' => ImportStatus::COMPLETED,
        ]);
        $allocation = [
            'import' => $allocationImport,
            'hospital' => $hospital,
            'state' => $state,
            'dispatchArea' => $dispatch,
            'speciality' => $speciality,
            'department' => $department,
            'urgency' => AllocationUrgency::EMERGENCY,
        ];
        AllocationFactory::createSequence([
            [...$allocation, 'createdAt' => new \DateTimeImmutable('2026-03-01 00:20:00'), 'arrivalAt' => new \DateTimeImmutable('2026-03-01 00:40:00')],
            [...$allocation, 'createdAt' => new \DateTimeImmutable('2026-03-15 12:00:00'), 'arrivalAt' => new \DateTimeImmutable('2026-03-15 12:20:00')],
            [...$allocation, 'createdAt' => new \DateTimeImmutable('2026-03-31 23:40:00'), 'arrivalAt' => new \DateTimeImmutable('2026-04-01 00:00:00')],
        ]);
        $connection->insert('closure_interval', [
            'hospital_id' => $hospital->getId(),
            'import_id' => $closureImport->getId(),
            'speciality_id' => $speciality->getId(),
            'department_id' => $department->getId(),
            'starts_at' => '2026-03-04 10:00:00',
            'ends_at' => '2026-03-29 11:00:00',
            'care_level' => 'emergency',
            'reason' => 'no_bed_capacity',
            'facility_kind' => 'clinic',
            'closure_unit' => 'period unit',
            'source_group_id' => 'period-group',
            'source_recorded_at' => '2026-03-04 09:00:00',
            'source_changed_at' => '2026-03-04 09:00:00',
        ]);

        return [
            'hospitalId' => (int) $hospital->getId(),
            'allocationImportId' => (int) $allocationImport->getId(),
            'closureImportId' => (int) $closureImport->getId(),
        ];
    }
}
