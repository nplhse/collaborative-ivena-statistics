<?php

declare(strict_types=1);

namespace App\Tests\DataFixtures\Unit\Generator\Application\Catalog;

use App\DataFixtures\Generator\Application\Catalog\CatalogLookupType;
use App\DataFixtures\Generator\Application\Catalog\CatalogMapping;
use App\Tests\DataFixtures\Support\AlternativeCatalog;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CatalogMappingTest extends TestCase
{
    #[DataProvider('names')]
    public function testReadsTheNamesOfTheAlternativeCatalog(CatalogLookupType $type, string $key, ?string $name): void
    {
        self::assertSame($name, CatalogMapping::fromJson(AlternativeCatalog::mappingJson())->name($type, $key));
    }

    public function testReadsTheSpecialityOfADepartment(): void
    {
        self::assertSame(['stroke-unit' => 'Innere Medizin'], CatalogMapping::fromJson(AlternativeCatalog::mappingJson())->specialityOfDepartment);
    }

    public function testAMappingWithNamesIsNotEmpty(): void
    {
        self::assertFalse(CatalogMapping::fromJson(AlternativeCatalog::mappingJson())->isEmpty());
    }

    public function testNoMappingIsEmpty(): void
    {
        self::assertTrue(CatalogMapping::none()->isEmpty());
    }

    public function testReadsAPinnedIndication(): void
    {
        $mapping = CatalogMapping::fromJson('{"format": "ivena-generator-catalog-mapping", "version": 1, "indications": {"211": {"normalized": "Normalized label", "raw": "Raw label"}}}');

        self::assertSame(['211' => ['normalized' => 'Normalized label', 'raw' => 'Raw label']], $mapping->indications);
    }

    public function testListsEveryProblemOfAFile(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains(
            'Catalog mapping "test.json" is invalid: unknown key "extra"; expected format "ivena-generator-catalog-mapping" version 1; '
            .'names.hospital: unknown type, expected one of department, speciality, assignment, occasion, infection, secondary_transport; '
            .'names.department.Kardiologie: expected a non-empty string; indications.21: expected a three-digit PZC code; '
            .'indications.322: expected an object with "normalized" and/or "raw".',
        );

        CatalogMapping::fromJson('{"format": "other", "names": {"hospital": {"A": "B"}, "department": {"Kardiologie": ""}}, "indications": {"21": {"normalized": "x"}, "322": {"code": "x"}}, "extra": 1}', 'test.json');
    }

    public function testRefusesAMissingFile(): void
    {
        $this->expectExceptionMessageIsOrContains('does not exist');
        CatalogMapping::fromFile('/nonexistent/mapping.json');
    }

    public function testRefusesBrokenJson(): void
    {
        $this->expectExceptionMessageIsOrContains('is not valid JSON');
        CatalogMapping::fromJson('{', 'broken.json');
    }

    /**
     * @return iterable<string, array{CatalogLookupType, string, ?string}>
     */
    public static function names(): iterable
    {
        yield 'a department' => [CatalogLookupType::Department, 'stroke-unit', 'Stroke Unit'];
        yield 'an assignment' => [CatalogLookupType::Assignment, 'RD', 'Rettungsdienst'];
        yield 'a department without a name' => [CatalogLookupType::Department, 'cardiology', null];
    }
}
