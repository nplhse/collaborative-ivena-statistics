<?php

declare(strict_types=1);

namespace App\Tests\Admin\Functional\Controller;

use App\Allocation\Domain\Enum\HospitalTier;
use App\Allocation\Infrastructure\Factory\AllocationFactory;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Content\Domain\Enum\PostStatus;
use App\Content\Infrastructure\Factory\PostFactory;
use App\Import\Domain\Entity\ImportBatchRun;
use App\Import\Domain\Entity\ImportBatchRunItem;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Default sort and filters of representative admin lists (#2547).
 */
#[ResetDatabase]
final class AdminListFilterTest extends WebTestCase
{
    use ClockSensitiveTrait;
    use Factories;

    /**
     * Fixture: Zeta (area North, basic), Alpha (area South, full), Mitte (area North, full), created in this order,
     * so an id sort would show Zeta first.
     */
    public function testTheHospitalListIsSortedByNameAndNarrowedByDispatchAreaAndTier(): void
    {
        $client = $this->adminClient();
        $north = DispatchAreaFactory::createOne(['name' => 'North']);
        $south = DispatchAreaFactory::createOne(['name' => 'South']);
        HospitalFactory::createOne(['name' => 'Klinikum Zeta', 'dispatchArea' => $north, 'tier' => HospitalTier::BASIC]);
        HospitalFactory::createOne(['name' => 'Klinikum Alpha', 'dispatchArea' => $south, 'tier' => HospitalTier::FULL]);
        HospitalFactory::createOne(['name' => 'Klinikum Mitte', 'dispatchArea' => $north, 'tier' => HospitalTier::FULL]);

        self::assertSame(['Klinikum Alpha', 'Klinikum Mitte', 'Klinikum Zeta'], $this->names($client->request(Request::METHOD_GET, '/admin/hospital')));

        $byArea = $client->request(Request::METHOD_GET, '/admin/hospital?'.http_build_query(['filters' => ['dispatchArea' => ['comparison' => '=', 'value' => $north->getId()]]]));
        self::assertSame(['Klinikum Mitte', 'Klinikum Zeta'], $this->names($byArea));

        $byTier = $client->request(Request::METHOD_GET, '/admin/hospital?'.http_build_query(['filters' => ['tier' => ['comparison' => '=', 'value' => HospitalTier::FULL->value]]]));
        self::assertSame(['Klinikum Alpha', 'Klinikum Mitte'], $this->names($byTier));
    }

    /**
     * Fixture: hospital A has allocations arriving on 2 and 20 March 2026, hospital B one arriving on 10 March 2026.
     */
    public function testTheAllocationListIsNarrowedByHospitalAndArrival(): void
    {
        $client = $this->adminClient();
        StateFactory::createOne();
        DispatchAreaFactory::createOne();
        SpecialityFactory::createOne();
        DepartmentFactory::createOne();
        AssignmentFactory::createOne();
        IndicationRawFactory::createOne();
        $hospitalA = HospitalFactory::createOne(['name' => 'Klinikum A']);
        $hospitalB = HospitalFactory::createOne(['name' => 'Klinikum B']);
        $earlyA = $this->allocation($hospitalA, '2026-03-02 08:00');
        $lateA = $this->allocation($hospitalA, '2026-03-20 08:00');
        $middleB = $this->allocation($hospitalB, '2026-03-10 08:00');

        $client->request(Request::METHOD_GET, '/admin/allocation?'.http_build_query(['filters' => ['hospital' => ['comparison' => '=', 'value' => $hospitalA->getId()]]]));
        self::assertEqualsCanonicalizing([$earlyA, $lateA], $this->rowIds($client));

        $client->request(Request::METHOD_GET, '/admin/allocation?'.http_build_query(['filters' => ['arrivalAt' => ['comparison' => 'between', 'value' => '2026-03-05T00:00', 'value2' => '2026-03-15T00:00']]]));
        self::assertSame([$middleB], $this->rowIds($client));
    }

    public function testThePostListIsNarrowedByStatus(): void
    {
        $client = $this->adminClient();
        $draft = PostFactory::createOne(['title' => 'Draft post', 'status' => PostStatus::DRAFT, 'publishedAt' => null]);
        PostFactory::createOne(['title' => 'Published post', 'status' => PostStatus::PUBLISHED]);

        $client->request(Request::METHOD_GET, '/admin/post?'.http_build_query(['filters' => ['status' => ['comparison' => '=', 'value' => PostStatus::DRAFT->value]]]));

        self::assertSame([(int) $draft->getId()], $this->rowIds($client));
    }

    /**
     * Fixture: run 1 started on 1 March 2026 with items "First A" and "First B", run 2 started on 2 March 2026 with
     * item "Second". The newest run comes first, the items of one run in the order they were queued.
     */
    public function testTheBatchRunItemListShowsTheNewestRunFirst(): void
    {
        $client = $this->adminClient();
        self::mockTime('2026-03-01 10:00:00');
        $this->batchRun(['First A', 'First B']);
        self::mockTime('2026-03-02 10:00:00');
        $this->batchRun(['Second']);

        $crawler = $client->request(Request::METHOD_GET, '/admin/import-batch-run-item');

        self::assertResponseIsSuccessful();
        self::assertSame(
            ['Second', 'First A', 'First B'],
            $crawler->filter('table.datagrid tbody tr[data-id] td[data-column="importName"]')->each(static fn (Crawler $cell): string => trim($cell->text())),
        );
    }

    private function adminClient(): KernelBrowser
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::new()->asAdmin()->create(['username' => 'list-filter-admin', 'locale' => 'en']));

        return $client;
    }

    /**
     * @param list<string> $importNames
     */
    private function batchRun(array $importNames): void
    {
        $run = new ImportBatchRun(['dry_run' => false]);
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $entityManager->persist($run);
        foreach ($importNames as $number => $importName) {
            $item = new ImportBatchRunItem($number + 1, $importName);
            $run->addItem($item);
            $entityManager->persist($item);
        }
        $entityManager->flush();
    }

    private function allocation(object $hospital, string $arrivalAt): int
    {
        return (int) AllocationFactory::createOne([
            'hospital' => $hospital,
            'import' => ImportFactory::createOne(['hospital' => $hospital]),
            'arrivalAt' => new \DateTimeImmutable($arrivalAt),
        ])->getId();
    }

    /**
     * @return list<string>
     */
    private function names(Crawler $crawler): array
    {
        self::assertResponseIsSuccessful();

        return array_values(array_filter(
            $crawler->filter('table.datagrid tbody tr[data-id] td[data-column="name"]')->each(static fn (Crawler $cell): string => trim($cell->text())),
            static fn (string $name): bool => str_starts_with($name, 'Klinikum '),
        ));
    }

    /**
     * @return list<int>
     */
    private function rowIds(KernelBrowser $client): array
    {
        self::assertResponseIsSuccessful();

        return array_map(
            static fn (string $id): int => (int) $id,
            $client->getCrawler()->filter('table.datagrid tbody tr[data-id]')->extract(['data-id']),
        );
    }
}
