<?php

declare(strict_types=1);

namespace App\Tests\Admin\Functional\Controller;

use App\Allocation\Infrastructure\Factory\AllocationFactory;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Tests\Support\Foundry\CreatesDataForTheClass;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use DAMA\DoctrineTestBundle\PHPUnit\ShareSetUpBeforeClassChanges;
use Doctrine\Bundle\DoctrineBundle\DataCollector\DoctrineDataCollector;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * The admin allocation list pages without collecting distinct ids over the whole table (#1197). Fixture: 25
 * allocations, one per hour from 1 March 2026 00:00; 21 of them in hospital "List North", 4 in "List South".
 */
#[ShareSetUpBeforeClassChanges]
final class AllocationCrudListTest extends WebTestCase
{
    use CreatesDataForTheClass;

    private KernelBrowser $client;

    private static int $adminId = 0;

    /** @var list<int> allocation ids, oldest first */
    private static array $ids = [];

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::createDataForTheClass(static function (): void {
            self::seed();
        });
    }

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $admin = self::getContainer()->get(EntityManagerInterface::class)->find(User::class, self::$adminId);
        self::assertInstanceOf(User::class, $admin);
        $this->client->loginUser($admin);
    }

    /**
     * 25 allocations, one per hour from 1 March 2026; every sixth hour is in the south. Created once for the class
     * (#2817).
     */
    private static function seed(): void
    {
        $admin = UserFactory::new()->asAdmin()->create(['username' => 'allocation-list-admin']);
        self::$adminId = (int) $admin->getId();
        StateFactory::createOne();
        DispatchAreaFactory::createOne();
        SpecialityFactory::createOne();
        DepartmentFactory::createOne();
        AssignmentFactory::createOne();
        IndicationRawFactory::createOne();
        $north = HospitalFactory::createOne(['name' => 'List North', 'createdBy' => $admin]);
        $south = HospitalFactory::createOne(['name' => 'List South', 'createdBy' => $admin]);
        $northImport = ImportFactory::createOne(['hospital' => $north, 'createdBy' => $admin]);
        $southImport = ImportFactory::createOne(['hospital' => $south, 'createdBy' => $admin]);
        for ($hour = 0; $hour < 25; ++$hour) {
            $inSouth = 0 === $hour % 6;
            self::$ids[] = (int) AllocationFactory::createOne([
                'hospital' => $inSouth ? $south : $north,
                'import' => $inSouth ? $southImport : $northImport,
                'createdAt' => new \DateTimeImmutable('2026-03-01 00:00:00')->modify(sprintf('+%d hours', $hour)),
            ])->getId();
        }
    }

    public function testTheFirstPageShowsTheNewestTwentyOfAll(): void
    {
        $this->client->request(Request::METHOD_GET, '/admin/allocation');

        self::assertResponseIsSuccessful();
        self::assertSame(array_reverse(\array_slice(self::$ids, 5)), $this->rowIds());
        self::assertMatchesRegularExpression('/\b25\b/', $this->client->getCrawler()->filter('.list-pagination-counter')->text());
    }

    public function testTheSecondPageShowsTheOldestFive(): void
    {
        $this->client->request(Request::METHOD_GET, '/admin/allocation?page=2');

        self::assertResponseIsSuccessful();
        self::assertSame(array_reverse(\array_slice(self::$ids, 0, 5)), $this->rowIds());
    }

    public function testSearchByHospitalNameCountsEachAllocationOnce(): void
    {
        $this->client->request(Request::METHOD_GET, '/admin/allocation?query=List%20South');

        self::assertResponseIsSuccessful();
        // Hours 0, 6, 12, 18 and 24 are in the south.
        self::assertSame([self::$ids[24], self::$ids[18], self::$ids[12], self::$ids[6], self::$ids[0]], $this->rowIds());
        self::assertMatchesRegularExpression('/\b5\b/', $this->client->getCrawler()->filter('.list-pagination-counter')->text());
    }

    public function testThePageIsReadWithoutADistinctIdQuery(): void
    {
        $this->client->enableProfiler();

        $this->client->request(Request::METHOD_GET, '/admin/allocation');

        self::assertResponseIsSuccessful();
        $profile = $this->client->getProfile();
        self::assertNotFalse($profile);
        $collector = $profile->getCollector('db');
        self::assertInstanceOf(DoctrineDataCollector::class, $collector);
        $distinctIdQueries = [];
        foreach ($collector->getQueries() as $queries) {
            foreach ($queries as $query) {
                if (1 === preg_match('/^SELECT DISTINCT \w+\.id AS id_0\b.* FROM allocation /', (string) $query['sql'])) {
                    $distinctIdQueries[] = $query['sql'];
                }
            }
        }
        self::assertSame([], $distinctIdQueries);
    }

    /**
     * @return list<int>
     */
    private function rowIds(): array
    {
        return array_map(
            static fn (string $id): int => (int) $id,
            $this->client->getCrawler()->filter('table.datagrid tbody tr[data-id]')->extract(['data-id']),
        );
    }
}
