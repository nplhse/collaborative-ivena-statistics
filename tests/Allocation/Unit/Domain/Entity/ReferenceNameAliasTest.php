<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\Domain\Entity;

use App\Allocation\Domain\Entity\Assignment;
use App\Allocation\Domain\Entity\AssignmentAlias;
use App\Allocation\Domain\Entity\Department;
use App\Allocation\Domain\Entity\DepartmentAlias;
use App\Allocation\Domain\Entity\Speciality;
use App\Allocation\Domain\Entity\SpecialityAlias;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Department, speciality and assignment aliases share the same rules; every test runs for both.
 */
final class ReferenceNameAliasTest extends TestCase
{
    #[DataProvider('aliasProvider')]
    public function testKeepsTheNameAndStoresItNormalized(\Closure $createAlias): void
    {
        /** @var AssignmentAlias|DepartmentAlias|SpecialityAlias $alias */
        $alias = $createAlias('  Geburtsabteilung  ', null);

        self::assertNull($alias->getId(), 'the id is set when the alias is persisted');
        self::assertSame('  Geburtsabteilung  ', $alias->getName());
        self::assertSame('geburtsabteilung', $alias->getNormalizedName());
    }

    public function testRenamingTrimsTheNameAndNormalizesItAgain(): void
    {
        $alias = new AssignmentAlias(new Assignment(), 'Notarzt', 'unambiguous_alias', 'admin');

        $alias->setName(' Notarzt  / RD ');

        self::assertSame('Notarzt  / RD', $alias->getName());
        self::assertSame('notarzt / rd', $alias->getNormalizedName());
    }

    #[DataProvider('aliasProvider')]
    public function testEmptyDatesAndNoteAreStoredAsNull(\Closure $createAlias): void
    {
        /** @var AssignmentAlias|DepartmentAlias|SpecialityAlias $alias */
        $alias = $createAlias('Innere', '');

        self::assertSame('historical', $alias->getClassification());
        self::assertSame('local-catalog', $alias->getSource());
        self::assertNull($alias->getValidFrom());
        self::assertNull($alias->getValidTo());
        self::assertNull($alias->getNote());
    }

    /**
     * @param array{string, string, ?string, ?string, ?string} $metadata
     */
    #[DataProvider('matchProvider')]
    public function testMatchesComparesEveryMetadataField(array $metadata, bool $expected): void
    {
        $alias = new DepartmentAlias(new Department(), 'Geburtsabteilung', 'historical', 'local-catalog', null, '', null);

        $matches = $alias->matches(...$metadata);

        self::assertSame($expected, $matches);
    }

    #[DataProvider('aliasProvider')]
    public function testApplyMetadataOverwritesTheStoredMetadata(\Closure $createAlias): void
    {
        /** @var AssignmentAlias|DepartmentAlias|SpecialityAlias $alias */
        $alias = $createAlias('Innere', null);

        $alias->applyMetadata('faulty_catalog', 'ivena-export', 'catalog typo', '2019-01-01', '2024-12-31');

        self::assertSame('faulty_catalog', $alias->getClassification());
        self::assertSame('ivena-export', $alias->getSource());
        self::assertSame('catalog typo', $alias->getNote());
        self::assertSame('2019-01-01', $alias->getValidFrom()?->format('Y-m-d'));
        self::assertSame('2024-12-31', $alias->getValidTo()?->format('Y-m-d'));
        self::assertTrue($alias->matches('faulty_catalog', 'ivena-export', 'catalog typo', '2019-01-01', '2024-12-31'));
    }

    public function testADepartmentAliasBelongsToItsDepartment(): void
    {
        $department = new Department()->setName('Geburtshilfe');

        $alias = new DepartmentAlias($department, 'Geburtsabteilung', 'historical', 'local-catalog', null, null, null);

        self::assertSame($department, $alias->getDepartment());
        self::assertCount(1, $department->getAliases());
    }

    public function testASpecialityAliasBelongsToItsSpeciality(): void
    {
        $speciality = new Speciality()->setName('Innere Medizin');

        $alias = new SpecialityAlias($speciality, 'Innere', 'historical', 'local-catalog', null, null, null);

        self::assertSame($speciality, $alias->getSpeciality());
        self::assertCount(1, $speciality->getAliases());
    }

    public function testAddingADepartmentAliasTwiceKeepsOneEntry(): void
    {
        $department = new Department();
        $alias = new DepartmentAlias($department, 'Geburtsabteilung', 'historical', 'local-catalog', null, null, null);

        $department->addAlias($alias);

        self::assertCount(1, $department->getAliases());
    }

    public function testAddingASpecialityAliasTwiceKeepsOneEntry(): void
    {
        $speciality = new Speciality();
        $alias = new SpecialityAlias($speciality, 'Innere', 'historical', 'local-catalog', null, null, null);

        $speciality->addAlias($alias);

        self::assertCount(1, $speciality->getAliases());
    }

    public function testDepartmentAliasRejectsAnUnparsedDate(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new DepartmentAlias(new Department(), 'Geburtsabteilung', 'historical', 'local-catalog', null, 'yesterday', null);
    }

    public function testSpecialityAliasRejectsAnUnparsedDate(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new SpecialityAlias(new Speciality(), 'Innere', 'historical', 'local-catalog', null, null, 'not-a-date');
    }

    /**
     * @return array<string, array{createAlias: \Closure(string, ?string): (AssignmentAlias|DepartmentAlias|SpecialityAlias)}>
     */
    public static function aliasProvider(): array
    {
        return [
            'department' => ['createAlias' => static fn (string $name, ?string $validFrom): DepartmentAlias => new DepartmentAlias(new Department(), $name, 'historical', 'local-catalog', null, $validFrom, null)],
            'assignment' => ['createAlias' => static fn (string $name, ?string $validFrom): AssignmentAlias => new AssignmentAlias(new Assignment(), $name, 'historical', 'local-catalog', null, $validFrom, null)],
            'speciality' => ['createAlias' => static fn (string $name, ?string $validFrom): SpecialityAlias => new SpecialityAlias(new Speciality(), $name, 'historical', 'local-catalog', null, $validFrom, null)],
        ];
    }

    /**
     * @return array<string, array{metadata: array{string, string, ?string, ?string, ?string}, expected: bool}>
     */
    public static function matchProvider(): array
    {
        return [
            'same metadata' => ['metadata' => ['historical', 'local-catalog', null, null, null], 'expected' => true],
            'other classification' => ['metadata' => ['unambiguous_alias', 'local-catalog', null, null, null], 'expected' => false],
            'other source' => ['metadata' => ['historical', 'ivena-export', null, null, null], 'expected' => false],
            'other note' => ['metadata' => ['historical', 'local-catalog', 'other note', null, null], 'expected' => false],
            'other valid from' => ['metadata' => ['historical', 'local-catalog', null, '2019-01-01', null], 'expected' => false],
            'other valid to' => ['metadata' => ['historical', 'local-catalog', null, null, '2024-12-31'], 'expected' => false],
        ];
    }
}
