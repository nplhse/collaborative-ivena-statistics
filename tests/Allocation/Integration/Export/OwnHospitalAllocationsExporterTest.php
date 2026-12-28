<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Integration\Export;

use App\Allocation\Application\Export\DTO\OwnHospitalAllocationsExportFilter;
use App\Allocation\Application\Export\OwnHospitalAllocationsExporter;
use App\Allocation\Domain\Enum\AllocationGender;
use App\Allocation\Domain\Enum\AllocationTransportType;
use App\Allocation\Domain\Enum\AllocationUrgency;
use App\Allocation\Infrastructure\Factory\AllocationFactory;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\IndicationNormalizedFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Factory\InfectionFactory;
use App\Allocation\Infrastructure\Factory\OccasionFactory;
use App\Allocation\Infrastructure\Factory\SecondaryTransportFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\User\Domain\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class OwnHospitalAllocationsExporterTest extends KernelTestCase
{
    public function testWriteCsvIncludesHeaderAndScopedRows(): void
    {
        self::bootKernel();

        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $other = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);

        StateFactory::createOne();
        DispatchAreaFactory::createOne();

        $ownedHospital = HospitalFactory::createOne(['owner' => $owner, 'name' => 'CSV Owned Hospital']);
        $foreignHospital = HospitalFactory::createOne(['owner' => $other, 'name' => 'CSV Foreign Hospital']);
        $this->seedAllocationDependencies($ownedHospital);

        AllocationFactory::createOne([
            'hospital' => $ownedHospital,
            'arrivalAt' => new \DateTimeImmutable('2026-01-15 10:00:00'),
        ]);
        AllocationFactory::createOne([
            'hospital' => $foreignHospital,
            'arrivalAt' => new \DateTimeImmutable('2026-01-15 11:00:00'),
        ]);

        $exporter = self::getContainer()->get(OwnHospitalAllocationsExporter::class);
        self::assertInstanceOf(OwnHospitalAllocationsExporter::class, $exporter);

        $filter = new OwnHospitalAllocationsExportFilter(
            dateFrom: new \DateTimeImmutable('2026-01-01'),
            dateTo: new \DateTimeImmutable('2026-01-31'),
        );

        $csv = $this->exportCsv($exporter, $owner, $filter);

        self::assertStringContainsString('Arrival at', $csv);
        self::assertStringContainsString('Dispatch Area', $csv);
        self::assertStringContainsString('CSV Owned Hospital', $csv);
        self::assertStringNotContainsString('CSV Foreign Hospital', $csv);
    }

    public function testWriteCsvUsesReadableEnumValues(): void
    {
        self::bootKernel();

        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        StateFactory::createOne();
        DispatchAreaFactory::createOne();
        $hospital = HospitalFactory::createOne(['owner' => $owner]);
        $this->seedAllocationDependencies($hospital);

        $indicationRaw = IndicationRawFactory::createOne(['name' => 'Chest pain raw text']);
        IndicationNormalizedFactory::createOne(['name' => 'Chest pain normalized']);

        AllocationFactory::createOne([
            'hospital' => $hospital,
            'arrivalAt' => new \DateTimeImmutable('2026-01-15 10:00:00'),
            'gender' => AllocationGender::MALE,
            'urgency' => AllocationUrgency::INPATIENT,
            'transportType' => AllocationTransportType::AIR,
            'indicationRaw' => $indicationRaw,
        ]);

        $exporter = self::getContainer()->get(OwnHospitalAllocationsExporter::class);
        self::assertInstanceOf(OwnHospitalAllocationsExporter::class, $exporter);

        $filter = new OwnHospitalAllocationsExportFilter(
            dateFrom: new \DateTimeImmutable('2026-01-01'),
            dateTo: new \DateTimeImmutable('2026-01-31'),
        );

        $csv = $this->exportCsv($exporter, $owner, $filter);

        self::assertStringContainsString('Male', $csv);
        self::assertStringContainsString('SK2', $csv);
        self::assertStringContainsString('Air', $csv);
        self::assertStringNotContainsString(',M,', $csv);
        self::assertStringNotContainsString(',A,', $csv);
    }

    public function testWriteCsvCanIncludeIndicationRawColumn(): void
    {
        self::bootKernel();

        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        StateFactory::createOne();
        DispatchAreaFactory::createOne();
        $hospital = HospitalFactory::createOne(['owner' => $owner]);
        $this->seedAllocationDependencies($hospital);

        $indicationRaw = IndicationRawFactory::createOne(['name' => 'Original indication text']);
        AllocationFactory::createOne([
            'hospital' => $hospital,
            'arrivalAt' => new \DateTimeImmutable('2026-01-15 10:00:00'),
            'indicationRaw' => $indicationRaw,
        ]);

        $exporter = self::getContainer()->get(OwnHospitalAllocationsExporter::class);
        self::assertInstanceOf(OwnHospitalAllocationsExporter::class, $exporter);

        $filterWithoutRaw = new OwnHospitalAllocationsExportFilter(
            dateFrom: new \DateTimeImmutable('2026-01-01'),
            dateTo: new \DateTimeImmutable('2026-01-31'),
        );
        $filterWithRaw = new OwnHospitalAllocationsExportFilter(
            dateFrom: new \DateTimeImmutable('2026-01-01'),
            dateTo: new \DateTimeImmutable('2026-01-31'),
            includeIndicationRaw: true,
        );

        $csvWithoutRaw = $this->exportCsv($exporter, $owner, $filterWithoutRaw);
        $csvWithRaw = $this->exportCsv($exporter, $owner, $filterWithRaw);

        self::assertStringNotContainsString('Raw Indication', $csvWithoutRaw);
        self::assertStringContainsString('Raw Indication', $csvWithRaw);
        self::assertStringContainsString('Original indication text', $csvWithRaw);
    }

    public function testWriteCsvIncludesAssignmentOccasionAndDepartmentWasClosedColumns(): void
    {
        self::bootKernel();

        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        StateFactory::createOne();
        DispatchAreaFactory::createOne();
        $hospital = HospitalFactory::createOne(['owner' => $owner]);
        $this->seedAllocationDependencies($hospital);

        $assignment = AssignmentFactory::createOne(['name' => 'Emergency assignment']);
        $occasion = OccasionFactory::createOne(['name' => 'Holiday occasion']);

        AllocationFactory::createOne([
            'hospital' => $hospital,
            'arrivalAt' => new \DateTimeImmutable('2026-01-15 10:00:00'),
            'age' => 45,
            'assignment' => $assignment,
            'occasion' => $occasion,
            'departmentWasClosed' => true,
        ]);

        $exporter = self::getContainer()->get(OwnHospitalAllocationsExporter::class);
        self::assertInstanceOf(OwnHospitalAllocationsExporter::class, $exporter);

        $filter = new OwnHospitalAllocationsExportFilter(
            dateFrom: new \DateTimeImmutable('2026-01-01'),
            dateTo: new \DateTimeImmutable('2026-01-31'),
        );

        $csv = $this->exportCsv($exporter, $owner, $filter);

        self::assertStringContainsString('Department was closed', $csv);
        self::assertStringContainsString('Assignment type', $csv);
        self::assertStringContainsString('Occasion', $csv);
        self::assertStringContainsString('Emergency assignment', $csv);
        self::assertStringContainsString('Holiday occasion', $csv);

        $row = $this->csvAssocRows($csv)[0];
        self::assertSame('2026-01-15 10:00:00', $row['Arrival at']);
        self::assertSame('True', $row['Department was closed']);
        self::assertSame('45', $row['Age']);
    }

    public function testWriteCsvUsesSequentialRowNumbers(): void
    {
        self::bootKernel();

        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        StateFactory::createOne();
        DispatchAreaFactory::createOne();
        $hospital = HospitalFactory::createOne(['owner' => $owner]);
        $this->seedAllocationDependencies($hospital);

        AllocationFactory::createOne([
            'hospital' => $hospital,
            'arrivalAt' => new \DateTimeImmutable('2026-01-15 10:00:00'),
        ]);
        AllocationFactory::createOne([
            'hospital' => $hospital,
            'arrivalAt' => new \DateTimeImmutable('2026-01-16 10:00:00'),
        ]);

        $exporter = self::getContainer()->get(OwnHospitalAllocationsExporter::class);
        self::assertInstanceOf(OwnHospitalAllocationsExporter::class, $exporter);

        $filter = new OwnHospitalAllocationsExportFilter(
            dateFrom: new \DateTimeImmutable('2026-01-01'),
            dateTo: new \DateTimeImmutable('2026-01-31'),
        );

        $csv = $this->exportCsv($exporter, $owner, $filter);
        $lines = array_values(array_filter(explode("\n", trim($csv))));

        self::assertSame('Row', str_getcsv($lines[0], escape: '\\')[0]);
        self::assertSame('1', str_getcsv($lines[1], escape: '\\')[0]);
        self::assertSame('2', str_getcsv($lines[2], escape: '\\')[0]);
    }

    public function testWriteCsvUsesGermanHeadersAndEnumLabelsForDeLocale(): void
    {
        self::bootKernel();

        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        StateFactory::createOne();
        DispatchAreaFactory::createOne();
        $hospital = HospitalFactory::createOne(['owner' => $owner]);
        $this->seedAllocationDependencies($hospital);

        AllocationFactory::createOne([
            'hospital' => $hospital,
            'arrivalAt' => new \DateTimeImmutable('2026-01-15 10:00:00'),
            'gender' => AllocationGender::MALE,
            'transportType' => AllocationTransportType::AIR,
        ]);

        $request = Request::create('/');
        $request->setLocale('de');
        $stack = self::getContainer()->get(RequestStack::class);
        self::assertInstanceOf(RequestStack::class, $stack);
        $stack->push($request);

        $exporter = self::getContainer()->get(OwnHospitalAllocationsExporter::class);
        self::assertInstanceOf(OwnHospitalAllocationsExporter::class, $exporter);

        $filter = new OwnHospitalAllocationsExportFilter(
            dateFrom: new \DateTimeImmutable('2026-01-01'),
            dateTo: new \DateTimeImmutable('2026-01-31'),
        );

        $csv = $this->exportCsv($exporter, $owner, $filter);

        self::assertStringContainsString('Ankunft am', $csv);
        self::assertStringContainsString('Leitstelle', $csv);
        self::assertStringContainsString('Zeile', $csv);
        self::assertStringContainsString('Männlich', $csv);
        self::assertStringContainsString('Luft', $csv);
    }

    public function testWriteCsvUsesGermanBooleanLabelsForDeLocale(): void
    {
        self::bootKernel();

        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        StateFactory::createOne();
        DispatchAreaFactory::createOne();
        $hospital = HospitalFactory::createOne(['owner' => $owner]);
        $this->seedAllocationDependencies($hospital);

        AllocationFactory::createOne([
            'hospital' => $hospital,
            'arrivalAt' => new \DateTimeImmutable('2026-01-15 10:00:00'),
            'age' => 45,
            'departmentWasClosed' => true,
            'requiresResus' => false,
        ]);

        $request = Request::create('/');
        $request->setLocale('de');
        $stack = self::getContainer()->get(RequestStack::class);
        self::assertInstanceOf(RequestStack::class, $stack);
        $stack->push($request);

        $exporter = self::getContainer()->get(OwnHospitalAllocationsExporter::class);
        self::assertInstanceOf(OwnHospitalAllocationsExporter::class, $exporter);

        $filter = new OwnHospitalAllocationsExportFilter(
            dateFrom: new \DateTimeImmutable('2026-01-01'),
            dateTo: new \DateTimeImmutable('2026-01-31'),
        );

        $csv = $this->exportCsv($exporter, $owner, $filter);

        $row = $this->csvAssocRows($csv)[0];
        self::assertSame('Wahr', $row['Abteilung war abgemeldet']);
        self::assertSame('Falsch', $row['Schockraum angefordert']);
    }

    public function testWriteCsvRespectsSelectedHospitalIds(): void
    {
        self::bootKernel();

        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);

        StateFactory::createOne();
        DispatchAreaFactory::createOne();

        $hospitalA = HospitalFactory::createOne(['owner' => $owner, 'name' => 'Hospital Alpha']);
        $hospitalB = HospitalFactory::createOne(['owner' => $owner, 'name' => 'Hospital Beta']);
        $this->seedAllocationDependencies($hospitalA);
        $this->seedAllocationDependencies($hospitalB);

        AllocationFactory::createOne([
            'hospital' => $hospitalA,
            'arrivalAt' => new \DateTimeImmutable('2026-01-15 10:00:00'),
        ]);
        AllocationFactory::createOne([
            'hospital' => $hospitalB,
            'arrivalAt' => new \DateTimeImmutable('2026-01-15 11:00:00'),
        ]);

        $exporter = self::getContainer()->get(OwnHospitalAllocationsExporter::class);
        self::assertInstanceOf(OwnHospitalAllocationsExporter::class, $exporter);

        $filter = new OwnHospitalAllocationsExportFilter(
            dateFrom: new \DateTimeImmutable('2026-01-01'),
            dateTo: new \DateTimeImmutable('2026-01-31'),
            hospitalIds: [(int) $hospitalA->getId()],
        );

        $csv = $this->exportCsv($exporter, $owner, $filter);

        self::assertStringContainsString('Hospital Alpha', $csv);
        self::assertStringNotContainsString('Hospital Beta', $csv);
    }

    public function testPublicExporterMetadataAndCount(): void
    {
        self::bootKernel();

        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        StateFactory::createOne();
        DispatchAreaFactory::createOne();
        $hospital = HospitalFactory::createOne(['owner' => $owner]);
        $this->seedAllocationDependencies($hospital);

        AllocationFactory::createOne([
            'hospital' => $hospital,
            'arrivalAt' => new \DateTimeImmutable('2026-01-15 10:00:00'),
        ]);

        $exporter = self::getContainer()->get(OwnHospitalAllocationsExporter::class);
        self::assertInstanceOf(OwnHospitalAllocationsExporter::class, $exporter);

        $filter = new OwnHospitalAllocationsExportFilter(
            dateFrom: new \DateTimeImmutable('2026-01-01'),
            dateTo: new \DateTimeImmutable('2026-01-31'),
        );

        self::assertSame(OwnHospitalAllocationsExporter::KEY, $exporter->key());
        self::assertMatchesRegularExpression('/^allocations-export-\d{4}-\d{2}-\d{2}\.csv$/', $exporter->buildFilename());
        self::assertSame([(int) $hospital->getId()], $exporter->resolveScopeHospitalIds($owner));
        self::assertSame(1, $exporter->count($owner, $filter));
        self::assertArrayHasKey('dateFrom', $exporter->serializeCriteria($filter));
    }

    public function testCountRejectsInvalidCriteria(): void
    {
        self::bootKernel();

        $exporter = self::getContainer()->get(OwnHospitalAllocationsExporter::class);
        self::assertInstanceOf(OwnHospitalAllocationsExporter::class, $exporter);

        $this->expectException(\InvalidArgumentException::class);
        $exporter->count(UserFactory::createOne(), new \stdClass());
    }

    public function testAssertCanExportDeniesUsersWithoutExportAccess(): void
    {
        self::bootKernel();

        $exporter = self::getContainer()->get(OwnHospitalAllocationsExporter::class);
        self::assertInstanceOf(OwnHospitalAllocationsExporter::class, $exporter);

        $user = UserFactory::createOne(['roles' => ['ROLE_USER']]);

        $this->expectException(\Symfony\Component\Security\Core\Exception\AccessDeniedException::class);
        $exporter->assertCanExport($user);
    }

    /**
     * @return list<array<string, string>>
     */
    private function csvAssocRows(string $csv): array
    {
        $lines = array_values(array_filter(
            explode("\n", trim($csv)),
            static fn (string $line): bool => '' !== $line,
        ));
        self::assertNotEmpty($lines);
        $header = str_getcsv($lines[0], escape: '\\');
        $rows = [];
        foreach (array_slice($lines, 1) as $line) {
            $cells = str_getcsv($line, escape: '\\');
            self::assertCount(\count($header), $cells);
            $combined = array_combine($header, $cells);
            self::assertIsArray($combined);
            $rows[] = $combined;
        }

        return $rows;
    }

    private function exportCsv(OwnHospitalAllocationsExporter $exporter, object $user, OwnHospitalAllocationsExportFilter $filter): string
    {
        $stream = fopen('php://temp', 'w+');
        self::assertIsResource($stream);

        $exporter->writeCsv($user, $filter, $stream);
        rewind($stream);
        $csv = stream_get_contents($stream) ?: '';
        fclose($stream);

        return $csv;
    }

    private function seedAllocationDependencies(object $hospital): void
    {
        ImportFactory::createOne(['name' => 'CSV Export Import', 'hospital' => $hospital]);
        SpecialityFactory::createOne(['name' => 'Innere Medizin']);
        DepartmentFactory::createOne(['name' => 'Kardiologie']);
        AssignmentFactory::createOne(['name' => 'Test Assignment']);
        OccasionFactory::createOne(['name' => 'Test Occasion']);
        SecondaryTransportFactory::createOne(['name' => 'Kapazitätsengpass']);
        InfectionFactory::createOne(['name' => 'Test Infection']);
        IndicationRawFactory::createOne(['name' => 'Test Indication Raw']);
        IndicationNormalizedFactory::createOne(['name' => 'Test Indication']);
    }
}
