<?php

declare(strict_types=1);

namespace App\Tests\Import\Integration\Infrastructure\Mapping;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Enum\AllocationGender;
use App\Allocation\Domain\Enum\AllocationTransportType;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Factory\InfectionFactory;
use App\Allocation\Infrastructure\Factory\OccasionFactory;
use App\Allocation\Infrastructure\Factory\SecondaryTransportFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Application\DTO\AllocationRowDTO;
use App\Import\Application\Exception\InvalidDateException;
use App\Import\Application\Exception\InvalidEnumException;
use App\Import\Application\Exception\ReferenceNotFoundException;
use App\Import\Domain\Entity\Import;
use App\Import\Infrastructure\CaseId\CaseIdHasher;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Import\Infrastructure\Mapping\AllocationImportFactory;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class AllocationImportFactoryTest extends KernelTestCase
{
    private Import $import;
    private AllocationImportFactory $factory;

    protected function setUp(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);

        UserFactory::createOne();

        $state = StateFactory::createOne(['name' => 'Test State']);
        $area = DispatchAreaFactory::createOne(['name' => 'Test Area', 'state' => $state]);
        $hospital = HospitalFactory::createOne(['name' => 'Test Hospital', 'state' => $state, 'dispatchArea' => $area]);
        $import = ImportFactory::createOne(['name' => 'Test Import', 'hospital' => $hospital]);

        AssignmentFactory::createOne(['name' => 'Patient']);
        OccasionFactory::createOne(['name' => 'Sonstiger Einsatz']);
        SecondaryTransportFactory::createOne(['name' => 'Kapazitätsengpass']);
        InfectionFactory::createOne(['name' => '3MRGN']);
        IndicationRawFactory::createOne(['name' => 'Test Indication', 'code' => 123]);

        $this->import = $em->getRepository(Import::class)->find($import->getId());

        $this->factory = self::getContainer()->get(AllocationImportFactory::class);
        $this->factory->warm();
    }

    /**
     * @param array<string, mixed> $override
     */
    private function makeDto(array $override = []): AllocationRowDTO
    {
        $dto = new AllocationRowDTO();
        $dto->dispatchArea = 'Test Area';
        $dto->createdAt = '07.01.2025 10:19';
        $dto->arrivalAt = '07.01.2025 13:14';
        $dto->gender = 'M';
        $dto->age = 74;
        $dto->requiresResus = true;
        $dto->requiresCathlab = true;
        $dto->isCPR = true;
        $dto->isVentilated = false;
        $dto->isShock = false;
        $dto->isPregnant = false;
        $dto->isWorkAccident = true;
        $dto->isWithPhysician = true;
        $dto->transportType = 'G';
        $dto->urgency = 1;
        $dto->assignment = 'Patient';
        $dto->occasion = 'Sonstiger Einsatz';
        $dto->secondaryTransport = 'Kapazitätsengpass';
        $dto->infection = '3MRGN';
        $dto->indication = 'Test Indication';
        $dto->indicationCode = 123;

        foreach ($override as $k => $v) {
            $dto->$k = $v;
        }

        return $dto;
    }

    public function testFromDtoSuccess(): void
    {
        $allocation = $this->factory->fromDto($this->makeDto(), $this->import);

        self::assertSame('Test Hospital', $allocation->getHospital()->getName());
        self::assertSame('Test Area', $allocation->getDispatchArea()->getName());

        self::assertSame('2025-01-07 10:19', $allocation->getCreatedAt()->format('Y-m-d H:i'));
        self::assertSame('2025-01-07 13:14', $allocation->getArrivalAt()->format('Y-m-d H:i'));

        self::assertSame(AllocationGender::MALE, $allocation->getGender());
        self::assertSame(74, $allocation->getAge());
        self::assertTrue($allocation->isRequiresResus());
        self::assertTrue($allocation->isRequiresCathlab());
        self::assertTrue($allocation->isCPR());
        self::assertFalse($allocation->isVentilated());
        self::assertFalse($allocation->isShock());
        self::assertFalse($allocation->isPregnant());
        self::assertTrue($allocation->isWorkAccident());
        self::assertTrue($allocation->isWithPhysician());

        self::assertSame(AllocationTransportType::tryFrom('G'), $allocation->getTransportType());

        self::assertSame('Test Indication', $allocation->getIndicationRaw()->getName());
        self::assertNotNull($allocation->getSecondaryTransport());
        self::assertSame('Kapazitätsengpass', $allocation->getSecondaryTransport()->getName());
    }

    public function testImportAndHospitalReferencesAreMarkedReadOnly(): void
    {
        $allocation = $this->factory->fromDto($this->makeDto(), $this->import);

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $uow = $em->getUnitOfWork();

        self::assertTrue($uow->isReadOnly($allocation->getImport()));
        self::assertTrue($uow->isReadOnly($allocation->getHospital()));
    }

    public function testSupplementaryFieldsAreMappedFromDto(): void
    {
        $allocation = $this->factory->fromDto($this->makeDto([
            'caseId' => '123456',
            'notes' => 'Unstructured note',
        ]), $this->import);

        $hasher = self::getContainer()->get(CaseIdHasher::class);
        self::assertSame($hasher->hashFrom('123456'), $allocation->getCaseIdHash());
        self::assertSame('Unstructured note', $allocation->getNotes());
    }

    public function testSupplementaryFieldsRemainNullWhenOmitted(): void
    {
        $allocation = $this->factory->fromDto($this->makeDto(), $this->import);

        self::assertNull($allocation->getCaseIdHash());
        self::assertNull($allocation->getNotes());
    }

    public function testUnknownDispatchAreaThrows(): void
    {
        $this->expectException(ReferenceNotFoundException::class);
        $this->factory->fromDto($this->makeDto(['dispatchArea' => 'XYZ']), $this->import);
    }

    public function testInvalidGenderThrows(): void
    {
        $this->expectException(InvalidEnumException::class);
        $this->factory->fromDto($this->makeDto(['gender' => 'Q']), $this->import);
    }

    /**
     * #1980: an allocation entered after the patient arrived keeps both times as recorded.
     */
    public function testArrivalBeforeAllocationTimeKeepsBothTimes(): void
    {
        $allocation = $this->factory->fromDto($this->makeDto(['createdAt' => '07.01.2025 10:19', 'arrivalAt' => '07.01.2025 10:14']), $this->import);

        self::assertSame('2025-01-07 10:19', $allocation->getCreatedAt()?->format('Y-m-d H:i'));
        self::assertSame('2025-01-07 10:14', $allocation->getArrivalAt()?->format('Y-m-d H:i'));
    }

    public function testInvalidArrivalDateThrows(): void
    {
        $this->expectException(InvalidDateException::class);
        $this->factory->fromDto($this->makeDto(['arrivalAt' => '31.02.2025 25:61']), $this->import);
    }

    public function testValidAssessmentFieldsAreMappedFromDto(): void
    {
        $allocation = $this->factory->fromDto($this->makeDto([
            'assessmentAirway' => 'free',
            'assessmentBreathing' => 'spontaneous',
            'assessmentCirculation' => 'stable',
            'assessmentDisability' => 'awake',
        ]), $this->import);

        $assessment = $allocation->getAssessment();
        self::assertNotNull($assessment);
        self::assertSame(\App\Allocation\Domain\Enum\AssessmentAirway::FREE, $assessment->getAirway());
        self::assertSame(\App\Allocation\Domain\Enum\AssessmentBreathing::SPONTANEOUS, $assessment->getBreathing());
        self::assertSame(\App\Allocation\Domain\Enum\AssessmentCirculation::STABLE, $assessment->getCirculation());
        self::assertSame(\App\Allocation\Domain\Enum\AssessmentDisability::AWAKE, $assessment->getDisability());
    }

    public function testPlaceholderAssessmentFieldsDoNotCreateAssessment(): void
    {
        $allocation = $this->factory->fromDto($this->makeDto([
            'assessmentAirway' => 'A-',
            'assessmentBreathing' => 'B-',
            'assessmentCirculation' => 'C-',
            'assessmentDisability' => 'D-',
        ]), $this->import);

        self::assertNull($allocation->getAssessment());
    }

    public function testFromDtoThrowsWhenImportHasNoHospital(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageIsOrContains('Import has no hospital assigned');

        $this->factory->fromDto(new AllocationRowDTO(), new Import());
    }

    public function testFromDtoThrowsWhenHospitalHasNoId(): void
    {
        $import = new Import()->setHospital(new Hospital());

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageIsOrContains('Import hospital has no id assigned');

        $this->factory->fromDto(new AllocationRowDTO(), $import);
    }

    public function testFromDtoThrowsWhenImportHasNoId(): void
    {
        $import = new Import()->setHospital($this->import->getHospital());

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageIsOrContains('Import has no id assigned');

        $this->factory->fromDto(new AllocationRowDTO(), $import);
    }
}
