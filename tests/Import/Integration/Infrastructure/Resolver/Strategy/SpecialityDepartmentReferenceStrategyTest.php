<?php

declare(strict_types=1);

namespace App\Tests\Import\Integration\Infrastructure\Resolver\Strategy;

use App\Allocation\Domain\Entity\Allocation;
use App\Allocation\Domain\Entity\Department;
use App\Allocation\Domain\Entity\DepartmentAlias;
use App\Allocation\Domain\Entity\Speciality;
use App\Allocation\Domain\Entity\SpecialityAlias;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Import\Application\Exception\ReferenceNotFoundException;
use App\Import\Infrastructure\Resolver\Strategy\SpecialityDepartmentReferenceStrategy;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;

final class SpecialityDepartmentReferenceStrategyTest extends DatabaseKernelTestCase
{
    private SpecialityDepartmentReferenceStrategy $strategy;

    protected function setUp(): void
    {
        self::bootKernel();

        UserFactory::createOne();
        $department = DepartmentFactory::createOne(['name' => 'Geburtshilfe']);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist(new DepartmentAlias($department, 'Geburtszentrum A', 'historical', 'local-catalog'));
        $em->persist(new DepartmentAlias($department, 'Geburtszentrum B', 'historical', 'local-catalog'));
        $em->persist(new DepartmentAlias($department, 'Entbindungsstation', 'historical', 'local-catalog'));
        $em->persist(new DepartmentAlias($department, 'Geburtsabteilung', 'historical', 'local-catalog'));
        $em->flush();

        $this->strategy = self::getContainer()->get(SpecialityDepartmentReferenceStrategy::class);
        $this->strategy->warm();
    }

    #[DataProvider('obstetricsDepartmentAliasProvider')]
    public function testResolvesObstetricsDepartmentAliasesToGeburtshilfe(string $importValue): void
    {
        $allocation = new Allocation();

        $this->strategy->apply(
            $allocation,
            null,
            $importValue,
            false,
            static fn (?bool $v): bool => $v ?? false,
        );

        self::assertSame('Geburtshilfe', $allocation->getDepartment()?->getName());
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function obstetricsDepartmentAliasProvider(): iterable
    {
        yield 'issue 125 Geburtszentrum A' => ['Geburtszentrum A'];
        yield 'issue 125 Entbindungsstation' => ['Entbindungsstation'];
        yield 'issue 125 Geburtsabteilung' => ['Geburtsabteilung'];
        yield 'geburtszentrum b' => ['Geburtszentrum B'];
    }

    public function testUnknownDepartmentStillThrowsReferenceNotFoundException(): void
    {
        $allocation = new Allocation();

        $this->expectException(ReferenceNotFoundException::class);

        $this->strategy->apply(
            $allocation,
            null,
            'Unbekanntes Department',
            false,
            static fn (?bool $v): bool => $v ?? false,
        );
    }

    public function testRequirePairResolvesKnownNames(): void
    {
        $speciality = SpecialityFactory::createOne(['name' => 'Innere Medizin']);
        DepartmentFactory::createOne(['name' => 'Kardiologie']);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist(new SpecialityAlias($speciality, 'Innere', 'historical', 'local-catalog'));
        $em->flush();
        $this->strategy->warm();

        $pair = $this->strategy->requirePair('Innere', 'Kardiologie');

        self::assertSame('Innere Medizin', $pair['speciality']->getName());
        self::assertSame('Kardiologie', $pair['department']->getName());
    }

    public function testRequirePairResolvesCanonicalNames(): void
    {
        SpecialityFactory::createOne(['name' => 'Innere Medizin']);
        DepartmentFactory::createOne(['name' => 'Kardiologie']);
        $this->strategy->warm();

        $pair = $this->strategy->requirePair('Innere Medizin', 'Kardiologie');

        self::assertSame('Innere Medizin', $pair['speciality']->getName());
        self::assertSame('Kardiologie', $pair['department']->getName());
    }

    public function testRequirePairRejectsUnknownSpeciality(): void
    {
        $this->expectException(ReferenceNotFoundException::class);

        $this->strategy->requirePair('Unbekanntes Fachgebiet', 'Geburtshilfe');
    }

    public function testWarmRejectsAliasThatCollidesWithAnotherDepartment(): void
    {
        $other = DepartmentFactory::createOne(['name' => 'Gynäkologie']);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist(new DepartmentAlias($other, 'Geburtshilfe', 'historical', 'local-catalog'));
        $em->flush();

        $this->expectException(\DomainException::class);

        $this->strategy->warm();
    }

    public function testWarmIgnoresABlankCanonicalName(): void
    {
        SpecialityFactory::createOne(['name' => '   ']);
        $this->strategy->warm();

        $this->expectException(ReferenceNotFoundException::class);

        $this->strategy->requirePair('   ', 'Kardiologie');
    }

    public function testWarmRejectsASpecialityAliasWhoseOwnerHasNoId(): void
    {
        $speciality = SpecialityFactory::createOne(['name' => 'Innere Medizin']);
        $alias = new SpecialityAlias($speciality, 'Innere', 'historical', 'local-catalog');
        $this->persistAliasWithUnsavedOwner($alias, 'speciality', new Speciality());

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessageIsOrContains('Speciality id must not be null.');

        $this->strategy->warm();
    }

    public function testWarmRejectsADepartmentAliasWhoseOwnerHasNoId(): void
    {
        $department = DepartmentFactory::createOne(['name' => 'Kardiologie']);
        $alias = new DepartmentAlias($department, 'Herzmedizin', 'historical', 'local-catalog');
        $this->persistAliasWithUnsavedOwner($alias, 'department', new Department());

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessageIsOrContains('Department id must not be null.');

        $this->strategy->warm();
    }

    /**
     * Saves the alias row, then points the managed alias at an owner that has no id yet.
     * warm() reads the alias row again and gets this managed instance from the unit of work.
     */
    private function persistAliasWithUnsavedOwner(object $alias, string $ownerProperty, object $unsavedOwner): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist($alias);
        $em->flush();

        new \ReflectionProperty($alias, $ownerProperty)->setValue($alias, $unsavedOwner);
    }
}
