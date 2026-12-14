<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Integration\Repository;

use App\Allocation\Domain\Entity\ClosureInterval;
use App\Allocation\Domain\Entity\Department;
use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Entity\Speciality;
use App\Allocation\Domain\Enum\ClosureCareLevel;
use App\Allocation\Domain\Enum\ClosureFacilityKind;
use App\Allocation\Domain\Enum\ClosureReason;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Allocation\Infrastructure\Repository\ClosureIntervalRepository;
use App\Import\Domain\Entity\Import;
use App\Import\Infrastructure\Factory\ImportFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

#[ResetDatabase]
final class ClosureIntervalRepositoryTest extends KernelTestCase
{
    use Factories;

    public function testDeleteByImportRemovesOnlyTheIntervalsOfThatImport(): void
    {
        self::bootKernel();
        $state = StateFactory::createOne(['name' => 'Hessen']);
        $hospital = HospitalFactory::createOne(['owner' => null, 'state' => $state, 'dispatchArea' => DispatchAreaFactory::createOne(['state' => $state])]);
        $speciality = SpecialityFactory::createOne(['name' => 'Innere Medizin']);
        $department = DepartmentFactory::createOne(['name' => 'Kardiologie']);
        $first = ImportFactory::createOne(['hospital' => $hospital]);
        $second = ImportFactory::createOne(['hospital' => $hospital]);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        foreach ([$first, $first, $second] as $import) {
            $em->persist($this->interval($hospital, $import, $speciality, $department));
        }
        $em->flush();

        $deleted = self::getContainer()->get(ClosureIntervalRepository::class)->deleteByImport($first);

        self::assertSame(2, $deleted);
        self::assertSame(1, $em->getRepository(ClosureInterval::class)->count([]));
    }

    private function interval(Hospital $hospital, Import $import, Speciality $speciality, Department $department): ClosureInterval
    {
        return new ClosureInterval()
            ->setHospital($hospital)
            ->setImport($import)
            ->setSpeciality($speciality)
            ->setDepartment($department)
            ->setStartsAt(new \DateTimeImmutable('2026-01-01 00:10:00'))
            ->setEndsAt(new \DateTimeImmutable('2026-01-01 01:10:00'))
            ->setCareLevel(ClosureCareLevel::EMERGENCY)
            ->setReason(ClosureReason::EMERGENCY_DEPARTMENT_OVERLOAD)
            ->setFacilityKind(ClosureFacilityKind::CLINIC)
            ->setSourceRecordedAt(new \DateTimeImmutable('2026-01-01 00:20:00'))
            ->setSourceChangedAt(new \DateTimeImmutable('2026-01-01 00:20:00'));
    }
}
