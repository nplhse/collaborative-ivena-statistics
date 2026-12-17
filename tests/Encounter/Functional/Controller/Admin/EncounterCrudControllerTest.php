<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Functional\Controller\Admin;

use App\Allocation\Infrastructure\Factory\AllocationFactory;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\IndicationNormalizedFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Factory\InfectionFactory;
use App\Allocation\Infrastructure\Factory\OccasionFactory;
use App\Allocation\Infrastructure\Factory\SecondaryTransportFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * The encounter list of the back office (#2698) with the test plugin: one encounter with a stay of the test plugin,
 * one without records. Counting and the menu order are covered by the unit tests of EncounterRecordCountRegistry
 * and ContributedAdminMenu.
 */
#[ResetDatabase]
final class EncounterCrudControllerTest extends WebTestCase
{
    use Factories;

    private KernelBrowser $client;

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
    }

    public function testAnAdminSeesTheListWithTheRecordsOfEachEncounterAndTheMenuSection(): void
    {
        [$withStay, $empty] = $this->encounters();
        $this->client->loginUser(UserFactory::new()->asAdmin()->create(['username' => 'encounter-admin']));

        $crawler = $this->client->request(Request::METHOD_GET, '/admin/encounters');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains(sprintf('tr[data-id="%d"]', $withStay), 'Inpatient stays (test) · 1');
        self::assertSelectorTextContains(sprintf('tr[data-id="%d"]', $empty), 'None, removed by the next cleanup');
        $menu = $crawler->filter('#main-menu')->text();
        self::assertStringContainsString('Encounter data', $menu);
        self::assertStringContainsString('Encounters', $menu);
    }

    public function testTheAssignmentSaysWhetherTheMatchingOrAnAccountAssignedIt(): void
    {
        [$automatic, $manual] = $this->encounters();
        $admin = UserFactory::new()->asAdmin()->create(['username' => 'encounter-admin']);
        // Reference data an allocation picks from.
        SpecialityFactory::createOne();
        DepartmentFactory::createOne();
        AssignmentFactory::createOne();
        OccasionFactory::createOne();
        SecondaryTransportFactory::createOne();
        InfectionFactory::createOne();
        IndicationRawFactory::createOne();
        IndicationNormalizedFactory::createOne();
        $this->assign($automatic, null);
        $this->assign($manual, (int) $admin->getId());
        $this->client->loginUser($admin);

        $this->client->request(Request::METHOD_GET, '/admin/encounters');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains(sprintf('tr[data-id="%d"]', $automatic), 'Automatic');
        self::assertSelectorTextContains(sprintf('tr[data-id="%d"]', $manual), 'By hand (encounter-admin)');
    }

    public function testTheFilterWithoutRecordsKeepsOnlyTheEmptyEncounter(): void
    {
        [$withStay, $empty] = $this->encounters();
        $this->client->loginUser(UserFactory::new()->asAdmin()->create(['username' => 'encounter-admin']));

        $crawler = $this->client->request(Request::METHOD_GET, '/admin/encounters', ['filters' => ['records' => '1']]);

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter(sprintf('tr[data-id="%d"]', $empty)));
        self::assertCount(0, $crawler->filter(sprintf('tr[data-id="%d"]', $withStay)));
    }

    public function testTheDetailPageIsReadOnly(): void
    {
        [$withStay] = $this->encounters();
        $this->client->loginUser(UserFactory::new()->asAdmin()->create(['username' => 'encounter-admin']));

        $this->client->request(Request::METHOD_GET, '/admin/encounters/'.$withStay);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Inpatient stays (test) · 1');
        $this->client->request(Request::METHOD_GET, '/admin/encounters/'.$withStay.'/edit');
        self::assertResponseStatusCodeSame(403);
    }

    public function testABoardMemberHasNoAccess(): void
    {
        $this->client->loginUser(UserFactory::new()->asBoardMember()->create(['username' => 'board']));

        $this->client->request(Request::METHOD_GET, '/admin/encounters');

        self::assertResponseStatusCodeSame(403);
    }

    private function assign(int $encounterId, ?int $userId): void
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);
        $hospitalId = $connection->fetchOne('SELECT hospital_id FROM encounter WHERE id = ?', [$encounterId]);
        $hospital = HospitalFactory::find(['id' => $hospitalId]);
        $allocation = AllocationFactory::createOne(['hospital' => $hospital]);

        $connection->executeStatement(
            "UPDATE encounter SET allocation_id = ?, allocation_assigned_at = '2026-10-12 13:00:00', allocation_assigned_by_id = ? WHERE id = ?",
            [$allocation->getId(), $userId, $encounterId],
        );
    }

    /**
     * @return array{int, int} the encounter with a stay, the encounter without records
     */
    private function encounters(): array
    {
        $state = StateFactory::createOne();
        $hospital = HospitalFactory::createOne(['owner' => UserFactory::createOne(), 'createdBy' => UserFactory::createOne(), 'state' => $state, 'dispatchArea' => DispatchAreaFactory::createOne(['state' => $state])]);
        $import = ImportFactory::createOne(['name' => 'stays', 'hospital' => $hospital, 'createdBy' => UserFactory::createOne(), 'type' => ImportType::ENCOUNTER, 'status' => ImportStatus::COMPLETED, 'filePath' => 'dummy/path']);
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);

        $ids = [];
        foreach (['stay', 'empty'] as $case) {
            $ids[] = (int) $connection->fetchOne(
                "INSERT INTO encounter (hospital_id, key_generation, case_key, anchor_at, age, sex, created_at) VALUES (?, 1, ?, '2026-10-12 12:00:00', 40, 'F', '2026-10-12 12:00:00') RETURNING id",
                [$hospital->getId(), hash('sha256', $case)],
            );
        }
        $connection->executeStatement(
            "INSERT INTO test_inpatient_stay (hospital_id, key_generation, import_id, encounter_id, stay_fingerprint, case_key, admitted_at, discharge_diagnosis, discharged_at)
             VALUES (?, 1, ?, ?, ?, ?, '2026-10-12 17:20:00', 'J18.9', NULL)",
            [$hospital->getId(), $import->getId(), $ids[0], hash('sha256', 'stay|a'), hash('sha256', 'stay')],
        );

        return [$ids[0], $ids[1]];
    }
}
