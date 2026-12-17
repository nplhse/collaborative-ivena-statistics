<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Tests\Integration\Infrastructure\Import;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Infrastructure\Factory\AllocationFactory;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Import\Application\Service\ImportDeletionService;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportType;
use App\Tests\Support\Encounter\EncounterDataFixtures;
use Cois\Plugin\EdVisit\Tests\Support\EdVisitDataFixtures;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Deleting an encounter import removes the visits it created through EdVisitSchemaHandler::removeForImport()
 * (ADR 029), with one visit per day:
 *
 * - import A covers 1–15 October: visits on the 1st, 5th, 10th, 12th and 15th
 * - import B covers 10–31 October: visits on the 10th, 12th, 15th, 20th and 31st
 *
 * B's visits of the 10th, 12th and 15th are known from A and skipped; B creates the 20th and 31st. Inserting the
 * overlapping imports is tested in plugins/ed-visit/tests/Integration/Infrastructure/EncounterRepositoryTest.
 */
#[ResetDatabase]
final class EdVisitImportDeletionTest extends KernelTestCase
{
    use EdVisitDataFixtures;
    use EncounterDataFixtures;
    use Factories;

    private const array DAYS_A = ['2026-10-01', '2026-10-05', '2026-10-10', '2026-10-12', '2026-10-15'];
    private const array DAYS_B = ['2026-10-10', '2026-10-12', '2026-10-15', '2026-10-20', '2026-10-31'];

    private Hospital $hospital;

    private Import $importA;

    private Import $importB;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->hospital = $this->encounterHospital();
        $this->importA = $this->encounterImport($this->hospital, 'A');
        $this->importB = $this->encounterImport($this->hospital, 'B');
        $this->importVisits($this->hospital, $this->importA, self::DAYS_A);
        $this->importVisits($this->hospital, $this->importB, self::DAYS_B);
    }

    public function testDeletingAnImportRemovesOnlyItsOwnVisitsAndKeepsAllocations(): void
    {
        $allocationImport = $this->encounterImport($this->hospital, 'IVENA', ImportType::ALLOCATION);
        $this->allocationFor($allocationImport);

        $this->deletionService()->delete($this->importB);

        self::assertSame(['A' => self::DAYS_A], $this->visitDaysByImport($this->hospital));
        self::assertSame(1, AllocationFactory::count(['import' => $allocationImport]));
    }

    public function testDeletingTheFirstImportRemovesVisitsThatTheLaterImportOnlySkipped(): void
    {
        $this->deletionService()->delete($this->importA);

        // Documented consequence (ADR 029): B must be reprocessed to restore the 10th, 12th and 15th.
        self::assertSame(['B' => ['2026-10-20', '2026-10-31']], $this->visitDaysByImport($this->hospital));
    }

    private function allocationFor(Import $import): void
    {
        AllocationFactory::createOne([
            'import' => $import,
            'hospital' => $this->hospital,
            'dispatchArea' => $this->hospital->getDispatchArea(),
            'state' => $this->hospital->getState(),
            'speciality' => SpecialityFactory::createOne(),
            'department' => DepartmentFactory::createOne(),
            'assignment' => AssignmentFactory::createOne(),
            'indicationRaw' => IndicationRawFactory::createOne(),
            'indicationNormalized' => null,
            'infection' => null,
            'occasion' => null,
            'secondaryTransport' => null,
            'assessment' => null,
        ]);
    }

    private function deletionService(): ImportDeletionService
    {
        $service = self::getContainer()->get(ImportDeletionService::class);
        self::assertInstanceOf(ImportDeletionService::class, $service);

        return $service;
    }
}
