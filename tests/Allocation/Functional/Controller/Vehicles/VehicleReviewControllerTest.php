<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Functional\Controller\Vehicles;

use App\Allocation\Application\FreeText\Extraction\FreeTextExtractionBackfill;
use App\Allocation\Domain\Entity\Hospital;
use App\Tests\Support\Allocation\FreeTextAllocationFixture;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use App\User\Domain\Security\UserRole;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * The vehicle review pages (ADR 054) on an invented fixture: hospital A, owned by the owner, names 'MTK 3-83-1' twice
 * and 'MTK 3-83-2' once; hospital B, without owner, names 'WM 3-84-1'.
 */
#[ResetDatabase]
final class VehicleReviewControllerTest extends WebTestCase
{
    use Factories;
    use FreeTextAllocationFixture;

    private KernelBrowser $client;

    private User $owner;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        [$hospitalA, $hospitalB] = $this->createFreeTextBase(2);
        $this->owner = UserFactory::createOne();
        $this->ownHospital($hospitalA);
        foreach (['MTK 3-83-1', 'MTK 3-83-1', 'MTK 3-83-2'] as $notes) {
            $this->allocationWithNotes($notes, ['hospital' => $hospitalA]);
        }
        $this->allocationWithNotes('WM 3-84-1', ['hospital' => $hospitalB]);

        /** @var FreeTextExtractionBackfill $backfill */
        $backfill = self::getContainer()->get(FreeTextExtractionBackfill::class);
        $backfill->run(100);
    }

    public function testTheOwnerSeesTheSpellingsOfOwnHospitalsInTheWorklist(): void
    {
        $this->client->loginUser($this->owner);

        $crawler = $this->client->request(Request::METHOD_GET, '/tools/vehicle-review');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.breadcrumb a[href="/tools"]');
        self::assertSame('/tools/vehicle-review/start', $crawler->filter('.page-header__primary a.btn-primary')->attr('href'));
        self::assertSelectorExists('[data-test="vehicle-review-progress"][data-done="0"][data-total="2"]');
        self::assertSelectorTextContains('table', '3-83-1');
        self::assertSelectorTextNotContains('table', '3-84-1');
    }

    public function testUsersWithoutOwnHospitalAreForbidden(): void
    {
        $this->client->loginUser(UserFactory::createOne(['roles' => [UserRole::USER, UserRole::PARTICIPANT]]));

        $this->client->request(Request::METHOD_GET, '/tools/vehicle-review');

        self::assertResponseStatusCodeSame(403);
    }

    public function testASpellingOfAnotherHospitalIsNotFoundForTheOwner(): void
    {
        $this->client->loginUser($this->owner);

        $this->client->request(Request::METHOD_GET, '/tools/vehicle-review/'.$this->vehicleId('3-84-1'));

        self::assertResponseStatusCodeSame(404);
    }

    /**
     * Start opens the most frequent open spelling (3-83-1, two allocations). Confirming it with the bulk option sets
     * the dispatch area on 3-83-2 too and opens 3-83-2 next.
     */
    public function testConfirmingOpensTheNextOpenSpelling(): void
    {
        $this->client->loginUser($this->owner);

        $this->client->request(Request::METHOD_GET, '/tools/vehicle-review/start');
        self::assertResponseRedirects('/tools/vehicle-review/'.$this->vehicleId('3-83-1'));
        $crawler = $this->client->followRedirect();

        $this->client->submit($crawler->selectButton('vehicle_review[confirm]')->form([
            'vehicle_review[type]' => 'nef',
            'vehicle_review[applyToCode]' => true,
        ]));

        self::assertResponseRedirects('/tools/vehicle-review/'.$this->vehicleId('3-83-2'));
        self::assertSame(
            [['call_sign' => '3-83-1', 'status' => 'confirmed', 'type' => 'nef', 'type_basis' => 'manual', 'has_area' => true],
                ['call_sign' => '3-83-2', 'status' => 'proposed', 'type' => 'rtw', 'type_basis' => 'middle_group', 'has_area' => true]],
            $this->connection()->fetchAllAssociative("SELECT call_sign, status, type, type_basis, dispatch_area_id IS NOT NULL AS has_area FROM vehicle WHERE region_code = 'MTK' ORDER BY call_sign"),
        );
    }

    public function testASpellingWithCodeCanBeConfirmedWithUnknownDispatchArea(): void
    {
        $this->client->loginUser($this->owner);
        $crawler = $this->client->request(Request::METHOD_GET, '/tools/vehicle-review/'.$this->vehicleId('3-83-2'));

        $this->client->submit($crawler->selectButton('vehicle_review[confirm]')->form([
            'vehicle_review[dispatchArea]' => '',
        ]));

        self::assertResponseRedirects();
        self::assertSame(
            ['status' => 'confirmed', 'dispatch_area_id' => null],
            $this->connection()->fetchAssociative("SELECT status, dispatch_area_id FROM vehicle WHERE call_sign = '3-83-2'"),
        );
    }

    private function ownHospital(Hospital $hospital): void
    {
        $hospital->setOwner($this->owner);
        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->flush();
    }

    private function vehicleId(string $callSign): int
    {
        return (int) $this->connection()->fetchOne('SELECT id FROM vehicle WHERE call_sign = :callSign', ['callSign' => $callSign]);
    }

    private function connection(): Connection
    {
        /** @var Connection $connection */
        $connection = self::getContainer()->get(Connection::class);

        return $connection;
    }
}
