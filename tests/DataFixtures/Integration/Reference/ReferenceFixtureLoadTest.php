<?php

declare(strict_types=1);

namespace App\Tests\DataFixtures\Integration\Reference;

use App\Allocation\Application\Geo\DistrictGeometryValidator;
use App\Allocation\Application\ReferenceCatalog\Package\ReferenceCatalogPackageWriter;
use App\Allocation\Application\ReferenceCatalog\ReferenceCatalogType;
use App\Allocation\Domain\Entity\DepartmentAlias;
use App\Allocation\Domain\Entity\DistrictGeometry;
use App\Allocation\Domain\Entity\SpecialityAlias;
use App\Allocation\Infrastructure\Query\DispatchAreaShapeStatusQuery;
use App\DataFixtures\Reference\SyntheticReferenceCatalogBuilder;
use App\Tests\Support\DataFixtures\LoadsFixtureGroups;
use DAMA\DoctrineTestBundle\PHPUnit\ShareSetUpBeforeClassChanges;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * The group `reference` loads the synthetic catalog; the class loads it once.
 */
#[ResetDatabase]
#[ShareSetUpBeforeClassChanges]
final class ReferenceFixtureLoadTest extends KernelTestCase
{
    use LoadsFixtureGroups;

    /** @var array<string, int> rows per catalog type in the synthetic package */
    private static array $packageCounts = [];

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::loadFixtureGroupsForTheClass(['reference']);

        self::bootKernel();
        /** @var ReferenceCatalogPackageWriter $writer */
        $writer = self::getContainer()->get(ReferenceCatalogPackageWriter::class);
        self::$packageCounts = new SyntheticReferenceCatalogBuilder($writer)->build()->meta->counts;
        self::ensureKernelShutdown();
    }

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
    }

    #[Test]
    #[DataProvider('catalogTypes')]
    public function everyCatalogTypeHasTheRowsOfThePackage(ReferenceCatalogType $type): void
    {
        /** @var EntityManagerInterface $entityManager */
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);

        self::assertSame(self::$packageCounts[$type->value], $this->rowCount($entityManager->getClassMetadata($type->entityClass())->getTableName()));
    }

    #[Test]
    public function theCatalogHas25DispatchAreasAnd208Indications(): void
    {
        self::assertSame(25, $this->rowCount('dispatch_area'));
        self::assertSame(208, $this->rowCount('indication_normalized'));
    }

    /**
     * #2229: the synthetic catalog is written without audit entries; the admin user of the fixtures still is.
     */
    #[Test]
    public function theSyntheticCatalogLeavesNoAuditEntries(): void
    {
        $catalogClasses = array_map(static fn (ReferenceCatalogType $type): string => $type->entityClass(), ReferenceCatalogType::cases());

        self::assertSame(0, (int) $this->connection()->fetchOne(
            'SELECT COUNT(*) FROM audit_log WHERE entity_class IN (?)',
            [[...$catalogClasses, DepartmentAlias::class, SpecialityAlias::class, DistrictGeometry::class]],
            [ArrayParameterType::STRING],
        ));
    }

    #[Test]
    public function everyHospitalHasCoordinatesAndNoneTakesPartYet(): void
    {
        self::assertSame(0, $this->rowCount('hospital WHERE latitude IS NULL OR is_participating = true OR owner_id IS NOT NULL'));
    }

    #[Test]
    public function departmentsHaveAliases(): void
    {
        self::assertGreaterThan(0, $this->rowCount('department_alias'));
    }

    #[Test]
    public function everyNormalizedIndicationHasALinkedRawRow(): void
    {
        self::assertSame(0, $this->rowCount('indication_normalized n LEFT JOIN indication_raw r ON r.normalized_id = n.id WHERE r.id IS NULL'));
    }

    #[Test]
    public function everyDistrictHasAUsableDemoGeometry(): void
    {
        $geometries = $this->connection()->fetchAllAssociative('SELECT geometry, geometry_provider, geometry_attribution FROM district_geometry');

        self::assertCount(26, $geometries);
        foreach ($geometries as $row) {
            self::assertSame('demo', $row['geometry_provider']);
            self::assertSame('© BKG (2023) dl-de/by-2-0 (Daten verändert)', $row['geometry_attribution']);
            self::assertTrue(DistrictGeometryValidator::isUsable((array) json_decode((string) $row['geometry'], true, 512, \JSON_THROW_ON_ERROR)));
        }
    }

    #[Test]
    public function everyDispatchAreaHasAShape(): void
    {
        /** @var DispatchAreaShapeStatusQuery $shapeStatus */
        $shapeStatus = self::getContainer()->get(DispatchAreaShapeStatusQuery::class);

        $statuses = $shapeStatus->all();

        self::assertCount(25, $statuses);
        foreach ($statuses as $status) {
            self::assertTrue($status->hasShape(), $status->name);
        }
    }

    /**
     * The flow that once failed in CI: two loads in one process, a fresh kernel in between.
     */
    #[Test]
    public function twoLoadsInOneProcessGiveTheSameCatalog(): void
    {
        $first = $this->loadAndDescribe();
        self::ensureKernelShutdown();
        self::bootKernel();
        $second = $this->loadAndDescribe();

        self::assertCount(60, $first['hospitals']);
        self::assertSame($first['hospitals'], $second['hospitals'], 'same hospitals and participation');
        self::assertSame($first['raw'], $second['raw'], 'same raw labels');
        self::assertSame($first['aliases'], $second['aliases'], 'same department aliases');
    }

    /**
     * @return array{hospitals: list<array<string, mixed>>, raw: list<array<string, mixed>>, aliases: list<array<string, mixed>>}
     */
    private function loadAndDescribe(): array
    {
        self::loadFixtureGroups(['participation']);

        $connection = $this->connection();

        // Public ids are name-based (ADR 020); database ids change after every purge.
        return [
            'hospitals' => $connection->fetchAllAssociative(
                'SELECT public_id, name, size, tier, beds, address_street, address_postal_code, latitude, longitude, is_participating
                 FROM hospital ORDER BY public_id',
            ),
            'raw' => $connection->fetchAllAssociative(
                'SELECT r.public_id, r.code, r.name, n.public_id AS target
                 FROM indication_raw r LEFT JOIN indication_normalized n ON n.id = r.target_id ORDER BY r.public_id',
            ),
            'aliases' => $connection->fetchAllAssociative('SELECT name FROM department_alias ORDER BY name'),
        ];
    }

    /**
     * @return iterable<string, array{ReferenceCatalogType}>
     */
    public static function catalogTypes(): iterable
    {
        foreach (ReferenceCatalogType::importOrder() as $type) {
            yield $type->value => [$type];
        }
    }

    /**
     * Rows of a table, or of a FROM clause with joins and a condition.
     */
    private function rowCount(string $from): int
    {
        return (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM '.$from);
    }

    private function connection(): Connection
    {
        /** @var Connection $connection */
        $connection = self::getContainer()->get(Connection::class);

        return $connection;
    }
}
