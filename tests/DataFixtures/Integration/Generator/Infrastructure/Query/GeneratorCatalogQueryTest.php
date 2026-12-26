<?php

declare(strict_types=1);

namespace App\Tests\DataFixtures\Integration\Generator\Infrastructure\Query;

use App\Allocation\Domain\Entity\Department;
use App\Allocation\Domain\Entity\Infection;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\IndicationNormalizedFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\DataFixtures\Generator\Infrastructure\Query\GeneratorCatalogQuery;
use App\User\Domain\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * The catalog rows the data generator samples from, in a stable order (#2762).
 */
#[ResetDatabase]
final class GeneratorCatalogQueryTest extends KernelTestCase
{
    public function testReadsCatalogRowsByName(): void
    {
        UserFactory::createOne();
        $surgery = DepartmentFactory::createOne(['name' => 'Surgery']);
        $cardiology = DepartmentFactory::createOne(['name' => 'Cardiology']);

        $query = $this->query();

        self::assertSame([
            ['id' => (int) $cardiology->getId(), 'name' => 'Cardiology'],
            ['id' => (int) $surgery->getId(), 'name' => 'Surgery'],
        ], $query->names(Department::class));
        self::assertSame((int) $cardiology->getId(), $query->firstId(Department::class));
        self::assertNull($query->firstId(Infection::class));
    }

    public function testReadsIndicationsAndOnlyTheMappedRawOnes(): void
    {
        // Inserted against the order of code and name, so the database ids do not give the expected order.
        $syncope = IndicationNormalizedFactory::createOne(['code' => 322, 'name' => 'Syncope']);
        $collapse = IndicationNormalizedFactory::createOne(['code' => 322, 'name' => 'Collapse']);
        $normalized = IndicationNormalizedFactory::createOne(['code' => 123, 'name' => 'Chest pain']);
        $mappedSyncope = IndicationRawFactory::createOne(['code' => 322, 'name' => 'Syncope raw', 'normalized' => $syncope]);
        $mapped = IndicationRawFactory::createOne(['code' => 123, 'name' => 'Chest pain raw', 'normalized' => $normalized]);
        IndicationRawFactory::createOne(['code' => 456, 'name' => 'Unmapped']);

        $query = $this->query();

        self::assertSame([
            ['id' => (int) $normalized->getId(), 'code' => '123', 'name' => 'Chest pain'],
            ['id' => (int) $collapse->getId(), 'code' => '322', 'name' => 'Collapse'],
            ['id' => (int) $syncope->getId(), 'code' => '322', 'name' => 'Syncope'],
        ], $query->normalizedIndications());
        self::assertSame([
            ['id' => (int) $mapped->getId(), 'normalized_id' => (int) $normalized->getId(), 'name' => 'Chest pain raw'],
            ['id' => (int) $mappedSyncope->getId(), 'normalized_id' => (int) $syncope->getId(), 'name' => 'Syncope raw'],
        ], $query->mappedRawIndications());
    }

    private function query(): GeneratorCatalogQuery
    {
        return self::getContainer()->get(GeneratorCatalogQuery::class);
    }
}
