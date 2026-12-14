<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Integration\Infrastructure\Query;

use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Encounter\Application\Contract\DepartmentCatalogInterface;
use App\Encounter\Infrastructure\Query\DepartmentCatalogQuery;
use App\User\Domain\Factory\UserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * DepartmentCatalogQuery finds the department of an import cell by name. The catalog holds "Kardiologie",
 * "Chirurgie" and "chirurgie".
 */
#[ResetDatabase]
final class DepartmentCatalogQueryTest extends KernelTestCase
{
    use Factories;

    /** @var array<string, int> */
    private array $departments = [];

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $createdBy = UserFactory::createOne();
        $this->departments['Kardiologie'] = (int) DepartmentFactory::createOne(['name' => 'Kardiologie', 'createdBy' => $createdBy])->getId();
        DepartmentFactory::createOne(['name' => 'Chirurgie', 'createdBy' => $createdBy]);
        DepartmentFactory::createOne(['name' => 'chirurgie', 'createdBy' => $createdBy]);
    }

    public function testADepartmentIsFoundByNameIgnoringCaseAndSurroundingSpaces(): void
    {
        $department = $this->catalog()->findByName(' KARDIOLOGIE ');

        self::assertSame($this->departments['Kardiologie'], $department?->getId());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function namesWithoutAUniqueDepartment(): iterable
    {
        yield 'unknown name' => ['Raumfahrtmedizin'];
        yield 'name of two catalog entries' => ['Chirurgie'];
    }

    #[DataProvider('namesWithoutAUniqueDepartment')]
    public function testANameWithoutAUniqueDepartmentFindsNone(string $name): void
    {
        $department = $this->catalog()->findByName($name);

        self::assertNull($department);
    }

    private function catalog(): DepartmentCatalogInterface
    {
        $catalog = self::getContainer()->get(DepartmentCatalogInterface::class);
        self::assertInstanceOf(DepartmentCatalogQuery::class, $catalog);

        return $catalog;
    }
}
