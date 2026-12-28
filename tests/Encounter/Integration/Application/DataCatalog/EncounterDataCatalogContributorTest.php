<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Integration\Application\DataCatalog;

use App\Allocation\Application\DTO\DataCatalog\CatalogCode;
use App\Allocation\Application\DTO\DataCatalog\CatalogObject;
use App\Allocation\Application\DTO\DataCatalog\CatalogVariable;
use App\Allocation\Application\Explore\DataCatalog\DataCatalogMetadataResolver;
use App\Allocation\Application\Explore\DataCatalog\DataCatalogType;
use App\Encounter\Application\DataCatalog\EncounterDataCatalogContributor;
use App\Encounter\Application\Security\EncounterAttribute;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The encounter object of the Explore data catalog (#1415): a core object, gated by
 * VIEW_CASES_IN_ANY_HOSPITAL, with columns from the Doctrine mapping of Encounter. The pages are tested in
 * tests/Encounter/Functional/DataCatalog/EncounterDataCatalogTest.
 */
final class EncounterDataCatalogContributorTest extends KernelTestCase
{
    public function testTheObjectIsAGatedCoreObjectWithEightVariables(): void
    {
        $definitions = $this->contributor()->dataObjects();

        self::assertCount(1, $definitions);
        self::assertSame(['encounter', false, EncounterAttribute::VIEW_CASES_IN_ANY_HOSPITAL], [$definitions[0]->key, $definitions[0]->contributedByPlugin, $definitions[0]->grantedAttribute]);
        self::assertSame(8, $this->object()->variableCount());
    }

    public function testGenderIsACodeListLabelledInTheEncounterDomain(): void
    {
        $gender = $this->variable($this->object(), 'encounter.gender');

        self::assertSame(['encounter', 'gender', DataCatalogType::CODE], [$gender->table, $gender->column, $gender->type]);
        self::assertSame(['M', 'F', 'X'], array_map(static fn (CatalogCode $code): string => $code->code, $gender->codes));
        self::assertSame(['encounter.review.value.gender_F', 'encounter'], [$gender->codes[1]->labelKey, $gender->codes[1]->domain]);
    }

    public function testAgeHasARangeInYears(): void
    {
        $age = $this->variable($this->object(), 'encounter.age');

        self::assertSame([0, 130, 'data_catalog.unit.years'], [$age->range?->min, $age->range?->max, $age->range?->unitKey]);
    }

    public function testTheAllocationIsAReferenceToTheAllocationTable(): void
    {
        $allocation = $this->variable($this->object(), 'encounter.allocation');

        self::assertSame(['allocation_id', DataCatalogType::REFERENCE, 'allocation'], [$allocation->column, $allocation->type, $allocation->referenceTable]);
    }

    private function contributor(): EncounterDataCatalogContributor
    {
        $contributor = self::getContainer()->get(EncounterDataCatalogContributor::class);
        self::assertInstanceOf(EncounterDataCatalogContributor::class, $contributor);

        return $contributor;
    }

    private function object(): CatalogObject
    {
        $resolver = self::getContainer()->get(DataCatalogMetadataResolver::class);
        self::assertInstanceOf(DataCatalogMetadataResolver::class, $resolver);

        return $resolver->resolve($this->contributor()->dataObjects()[0]);
    }

    private function variable(CatalogObject $object, string $key): CatalogVariable
    {
        $variable = $object->variable($key);
        self::assertInstanceOf(CatalogVariable::class, $variable, $key);

        return $variable;
    }
}
