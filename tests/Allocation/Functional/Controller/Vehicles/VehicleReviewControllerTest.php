<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Functional\Controller\Vehicles;

use App\Allocation\Application\FreeText\Extraction\FreeTextExtractionBackfill;
use App\Allocation\Domain\Entity\Hospital;
use App\Tests\Support\Allocation\FreeTextAllocationFixture;
use App\Tests\Support\Security\CsrfTokens;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use App\User\Domain\Security\UserRole;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * The vehicle review pages (ADR 054) on an invented fixture: hospital A, owned by the owner, names 'MTK 3-83-1' twice
 * and 'MTK 3-83-2' once; hospital B, without owner, names 'WM 3-84-1'.
 */
#[ResetDatabase]
final class VehicleReviewControllerTest extends WebTestCase
{
    use CsrfTokens;
    use FreeTextAllocationFixture;

    private KernelBrowser $client;

    private User $owner;

    private Hospital $ownHospitalEntity;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        [$hospitalA, $hospitalB] = $this->createFreeTextBase(2);
        $this->owner = UserFactory::createOne();
        $this->ownHospital($hospitalA);
        $this->ownHospitalEntity = $hospitalA;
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

    /**
     * The case file of an own allocation shows the named vehicle (ADR 054), and the list filter keeps a confirmed one.
     */
    public function testTheCaseFileShowsTheVehicleAndTheListFiltersConfirmedVehicles(): void
    {
        $this->owner->setRoles([UserRole::USER, UserRole::PARTICIPANT]);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->flush();
        // The backfill writes the vehicle links with SQL; the allocations created by the factory must be read again.
        $em->clear();
        $this->client->loginUser($this->owner);
        $publicId = (string) $this->connection()->fetchOne("SELECT a.public_id FROM allocation a JOIN allocation_vehicle av ON av.allocation_id = a.id JOIN vehicle v ON v.id = av.vehicle_id WHERE v.call_sign = '3-83-2'");

        $this->client->request(Request::METHOD_GET, '/explore/allocation/'.$publicId);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-testid="allocation-free-text-vehicles"]', 'MTK 3-83-2');
        self::assertSelectorExists('[data-testid="allocation-free-text-vehicles"] [data-status="proposed"]');

        $crawler = $this->client->request(Request::METHOD_GET, '/explore/allocation?vehicle=any');

        self::assertResponseIsSuccessful();
        self::assertSame('any', $crawler->filter('[data-testid="allocation-filter-vehicle"] option[selected]')->attr('value'));
        self::assertSelectorTextContains('body', 'With vehicle');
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

    /**
     * Skipping 3-83-1 opens 3-83-2. Rejecting 3-83-2 then finds no open spelling after it and returns to the worklist.
     */
    public function testSkippingAndRejectingTheLastOpenSpelling(): void
    {
        $this->client->loginUser($this->owner);

        $this->client->request(Request::METHOD_GET, '/tools/vehicle-review/'.$this->vehicleId('3-83-1').'/skip');
        self::assertResponseRedirects('/tools/vehicle-review/'.$this->vehicleId('3-83-2'));

        $crawler = $this->client->followRedirect();
        $this->client->submit($crawler->selectButton('vehicle_review[reject]')->form());

        self::assertResponseRedirects('/tools/vehicle-review');
        self::assertSame('rejected', $this->connection()->fetchOne("SELECT status FROM vehicle WHERE call_sign = '3-83-2'"));
    }

    public function testADecidedSpellingCannotBeDecidedAgain(): void
    {
        $this->client->loginUser($this->owner);
        $crawler = $this->client->request(Request::METHOD_GET, '/tools/vehicle-review/'.$this->vehicleId('3-83-2'));
        $form = $crawler->selectButton('vehicle_review[reject]')->form();
        $this->client->submit($form);

        $this->client->submit($form);

        self::assertResponseStatusCodeSame(403);
    }

    public function testAdministratorsSeeAndDecideSpellingsOfEveryHospital(): void
    {
        $this->client->loginUser(UserFactory::createOne(['roles' => [UserRole::USER, UserRole::ADMIN]]));

        $crawler = $this->client->request(Request::METHOD_GET, '/tools/vehicle-review/'.$this->vehicleId('3-84-1'));

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->selectButton('vehicle_review[confirm]'));
    }

    /**
     * After 3-83-1 is confirmed with a dispatch centre, 3-83-2 shows that centre as its one candidate, from the confirmed
     * MTK vehicle and its own allocation. A spelling without code (4-85-1) has no bulk option and is confirmed with the
     * dispatch centre of its allocation.
     */
    public function testCandidatesComeFromConfirmedVehiclesOfTheCode(): void
    {
        $this->allocationWithNotes('4-85-1', ['hospital' => $this->ownHospitalEntity]);
        /** @var FreeTextExtractionBackfill $backfill */
        $backfill = self::getContainer()->get(FreeTextExtractionBackfill::class);
        $backfill->run(100);
        $this->client->loginUser($this->owner);

        $crawler = $this->client->request(Request::METHOD_GET, '/tools/vehicle-review/'.$this->vehicleId('3-83-1'));
        $this->client->submit($crawler->selectButton('vehicle_review[confirm]')->form());
        $crawler = $this->client->request(Request::METHOD_GET, '/tools/vehicle-review/'.$this->vehicleId('3-83-2'));

        self::assertCount(1, $crawler->filter('[data-test="vehicle-review-candidate"]'));

        $crawler = $this->client->request(Request::METHOD_GET, '/tools/vehicle-review/'.$this->vehicleId('4-85-1'));
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-test="vehicle-review-apply-to-code"]'));
        $this->client->submit($crawler->selectButton('vehicle_review[confirm]')->form());
        self::assertSame('confirmed', $this->connection()->fetchOne("SELECT status FROM vehicle WHERE call_sign = '4-85-1'"));
    }

    /**
     * An administrator confirms MTK 3-83-1, changes its type on the same page, reopens it, then merges MTK 3-83-2 into
     * it by typing the spelling. The page of MTK 3-83-1 then lists the alias.
     */
    public function testAdministratorsCorrectAndMergeSpellings(): void
    {
        $this->client->loginUser(UserFactory::createOne(['roles' => [UserRole::USER, UserRole::ADMIN]]));
        $url = '/tools/vehicle-review/'.$this->vehicleId('3-83-1');

        $crawler = $this->client->request(Request::METHOD_GET, $url);
        $this->client->submit($crawler->selectButton('vehicle_review[confirm]')->form());
        $crawler = $this->client->request(Request::METHOD_GET, $url);
        $this->client->submit($crawler->selectButton('vehicle_review[confirm]')->form(['vehicle_review[type]' => 'ktw']));
        self::assertResponseRedirects($url);
        self::assertSame(['status' => 'confirmed', 'type' => 'ktw'], $this->connection()->fetchAssociative("SELECT status, type FROM vehicle WHERE call_sign = '3-83-1'"));

        $crawler = $this->client->request(Request::METHOD_GET, $url);
        $this->client->submit($crawler->selectButton('vehicle_review[reopen]')->form());
        self::assertSame('proposed', $this->connection()->fetchOne("SELECT status FROM vehicle WHERE call_sign = '3-83-1'"));

        $crawler = $this->client->request(Request::METHOD_GET, '/tools/vehicle-review/'.$this->vehicleId('3-83-2'));
        $this->client->submit($crawler->filter('[data-test="vehicle-review-merge"]')->form(['spelling' => 'MTK 3/83/1']));
        self::assertResponseRedirects($url);

        $crawler = $this->client->followRedirect();
        self::assertSame(['MTK 3-83-2'], $crawler->filter('[data-test="vehicle-review-alias"] a')->each(static fn ($link): string => trim($link->text())));

        $this->client->request(Request::METHOD_GET, '/tools/vehicle-review/'.$this->vehicleId('3-83-2'));
        self::assertSelectorExists('[data-status="alias"]');
        self::assertSelectorExists('[data-test="vehicle-review-alias-of"]');
    }

    /**
     * A no-code '3-83-1' in hospital A is merged into the suggested MTK 3-83-1 and unlinked again from its own page. A
     * typed spelling that names nothing and a merge of MTK 3-83-1 into its own alias are refused with a message (the
     * other typed spellings are in VehicleMergeTargetTest); a
     * forged token and a decision on an alias are refused with 403, unlinking a spelling that is no alias changes nothing. A confirmed spelling can be rejected by an administrator.
     */
    public function testAdministratorsMergeBySuggestionUnlinkAndGetRefusals(): void
    {
        $this->allocationWithNotes('3-83-1', ['hospital' => $this->ownHospitalEntity]);
        /** @var FreeTextExtractionBackfill $backfill */
        $backfill = self::getContainer()->get(FreeTextExtractionBackfill::class);
        $backfill->run(100);
        $noCode = (int) $this->connection()->fetchOne("SELECT id FROM vehicle WHERE region_code IS NULL AND call_sign = '3-83-1'");
        $mtk = (int) $this->connection()->fetchOne("SELECT id FROM vehicle WHERE region_code = 'MTK' AND call_sign = '3-83-1'");
        $this->client->loginUser(UserFactory::createOne(['roles' => [UserRole::USER, UserRole::ADMIN]]));

        $crawler = $this->client->request(Request::METHOD_GET, '/tools/vehicle-review/'.$noCode);
        $this->client->submit($crawler->filter('[data-test="vehicle-review-merge"]')->form(['target' => (string) $mtk]));
        self::assertResponseRedirects('/tools/vehicle-review/'.$mtk);
        self::assertSame($mtk, (int) $this->connection()->fetchOne('SELECT alias_of_id FROM vehicle WHERE id = :id', ['id' => $noCode]));

        $crawler = $this->client->request(Request::METHOD_GET, '/tools/vehicle-review/'.$mtk);
        $this->client->submit($crawler->filter('[data-test="vehicle-review-merge"]')->form(['spelling' => '3-83-1']));
        self::assertResponseRedirects('/tools/vehicle-review/'.$mtk);
        $this->client->followRedirect();
        self::assertSelectorExists('.alert-danger');

        $crawler = $this->client->request(Request::METHOD_GET, '/tools/vehicle-review/'.$noCode);
        $this->client->submit($crawler->filter('form[name="vehicle_review"]')->form());
        self::assertResponseStatusCodeSame(403);
        $unlink = $crawler->filter('#vehicle-unlink-'.$noCode)->form();
        $this->client->submit($unlink);
        self::assertResponseRedirects('/tools/vehicle-review/'.$mtk);
        self::assertNull($this->connection()->fetchOne('SELECT alias_of_id FROM vehicle WHERE id = :id', ['id' => $noCode]));
        $this->client->submit($unlink);
        self::assertResponseRedirects('/tools/vehicle-review/'.$noCode);
        $this->client->request(Request::METHOD_POST, '/tools/vehicle-review/'.$noCode.'/unlink', ['_token' => 'forged']);
        self::assertResponseStatusCodeSame(403);

        $crawler = $this->client->request(Request::METHOD_GET, '/tools/vehicle-review/'.$noCode);
        $this->client->submit($crawler->filter('[data-test="vehicle-review-merge"]')->form(['spelling' => 'XY 9-99-9']));
        self::assertResponseRedirects('/tools/vehicle-review/'.$noCode);
        self::assertNull($this->connection()->fetchOne('SELECT alias_of_id FROM vehicle WHERE id = :id', ['id' => $noCode]));

        $this->client->request(Request::METHOD_POST, '/tools/vehicle-review/'.$noCode.'/merge', ['_token' => 'forged', 'target' => (string) $mtk]);
        self::assertResponseStatusCodeSame(403);

        $crawler = $this->client->request(Request::METHOD_GET, '/tools/vehicle-review/'.$mtk);
        $this->client->submit($crawler->selectButton('vehicle_review[confirm]')->form());
        $crawler = $this->client->request(Request::METHOD_GET, '/tools/vehicle-review/'.$mtk);
        $this->client->submit($crawler->selectButton('vehicle_review[reject]')->form());
        self::assertResponseRedirects('/tools/vehicle-review/'.$mtk);
        self::assertSame('rejected', $this->connection()->fetchOne('SELECT status FROM vehicle WHERE id = :id', ['id' => $mtk]));
    }

    public function testOwnersCannotMergeSpellings(): void
    {
        $this->client->loginUser($this->owner);
        $vehicleId = $this->vehicleId('3-83-2');

        $this->client->request(Request::METHOD_POST, '/tools/vehicle-review/'.$vehicleId.'/merge', [
            'spelling' => 'MTK 3-83-1',
            '_token' => $this->csrfToken($this->client, 'vehicle_merge_'.$vehicleId),
        ]);

        self::assertResponseStatusCodeSame(403);
        self::assertNull($this->connection()->fetchOne("SELECT alias_of_id FROM vehicle WHERE call_sign = '3-83-2'"));
    }

    public function testOwnersCannotUnlinkSpellings(): void
    {
        $main = $this->vehicleId('3-83-1');
        $alias = $this->vehicleId('3-83-2');
        $this->connection()->executeStatement('UPDATE vehicle SET alias_of_id = :main WHERE id = :alias', ['main' => $main, 'alias' => $alias]);
        $this->client->loginUser($this->owner);

        $this->client->request(Request::METHOD_POST, '/tools/vehicle-review/'.$alias.'/unlink', [
            '_token' => $this->csrfToken($this->client, 'vehicle_unlink_'.$alias),
        ]);

        self::assertResponseStatusCodeSame(403);
        self::assertSame($main, (int) $this->connection()->fetchOne('SELECT alias_of_id FROM vehicle WHERE id = :id', ['id' => $alias]));
    }

    /**
     * The details page (#3241) has the access rule of the review page.
     */
    public function testTheTitleOpensTheDetailsOfOwnSpellings(): void
    {
        $this->client->loginUser($this->owner);

        $crawler = $this->client->request(Request::METHOD_GET, '/tools/vehicle-review?search=3-83-1');
        $crawler = $this->client->click($crawler->filter('table.table tbody td.data-table-cell--primary a')->link());

        self::assertResponseIsSuccessful();
        $id = $this->vehicleId('3-83-1');
        self::assertStringEndsWith('/tools/vehicle-review/'.$id.'/details?search=3-83-1', $crawler->getUri() ?? '');
        self::assertSame('2', $crawler->filter('[data-testid="vehicle-occurrences"]')->text());
        self::assertSame('without prefix: 2', $crawler->filter('[data-testid="vehicle-prefixes"]')->text());
        self::assertCount(2, $crawler->filter('[data-testid="sample-allocations"] tbody a'));
        self::assertSame('/tools/vehicle-review/'.$id.'?search=3-83-1', $crawler->filter('[data-testid="review-details-review"]')->attr('href'));

        $this->client->request(Request::METHOD_GET, '/tools/vehicle-review/'.$this->vehicleId('3-84-1').'/details');
        self::assertResponseStatusCodeSame(404);
    }

    /**
     * MTK 3-83-2 is an alias of MTK 3-83-1: administrators see the aliases and may unlink them, owners see neither.
     */
    public function testTheDetailsConnectAnAliasWithItsMainSpelling(): void
    {
        $main = $this->vehicleId('3-83-1');
        $alias = $this->vehicleId('3-83-2');
        $this->connection()->executeStatement('UPDATE vehicle SET alias_of_id = :main WHERE id = :alias', ['main' => $main, 'alias' => $alias]);

        $this->client->loginUser($this->owner);
        $crawler = $this->client->request(Request::METHOD_GET, '/tools/vehicle-review/'.$alias.'/details');
        self::assertSame('/tools/vehicle-review/'.$main.'/details', $crawler->filter('[data-testid="vehicle-canonical"] a')->attr('href'));
        self::assertSelectorNotExists('[data-testid="review-details-review"]');
        $crawler = $this->client->request(Request::METHOD_GET, '/tools/vehicle-review/'.$main.'/details');
        self::assertSame('3', $crawler->filter('[data-testid="vehicle-occurrences"]')->text());
        self::assertSelectorNotExists('[data-testid="vehicle-aliases"]');

        $this->client->loginUser(UserFactory::createOne(['roles' => [UserRole::USER, UserRole::ADMIN]]));
        $crawler = $this->client->request(Request::METHOD_GET, '/tools/vehicle-review/'.$main.'/details');
        self::assertSame('/tools/vehicle-review/'.$alias.'/details', $crawler->filter('[data-testid="vehicle-aliases"] a')->attr('href'));
        $this->client->request(Request::METHOD_GET, '/tools/vehicle-review/'.$alias.'/details');
        self::assertSelectorExists('[data-testid="review-details-review"]');
    }

    private function ownHospital(Hospital $hospital): void
    {
        $this->owner->addHospital($hospital);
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
