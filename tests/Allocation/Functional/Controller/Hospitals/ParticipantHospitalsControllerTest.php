<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Functional\Controller\Hospitals;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Enum\SubmissionRhythm;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Shared\Infrastructure\Audit\Entity\AuditEntry;
use App\Tests\Support\Translation\AssertsNoMissingTranslations;
use App\User\Domain\Factory\UserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

#[ResetDatabase]
final class ParticipantHospitalsControllerTest extends WebTestCase
{
    use AssertsNoMissingTranslations;
    use Factories;

    public function testHospitalsIndexRedirectsWhenNotAuthenticated(): void
    {
        $client = self::createClient();
        $client->request(Request::METHOD_GET, '/hospitals');

        self::assertResponseRedirects('/login');
    }

    public function testHospitalsIndexIsForbiddenWithoutParticipantRole(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne(['roles' => ['ROLE_USER']]);

        $client->loginUser($user);
        $client->request(Request::METHOD_GET, '/hospitals');

        self::assertResponseStatusCodeSame(403);
    }

    public function testEditGeneralPageRendersGermanChoiceLabels(): void
    {
        $client = self::createClient();
        $client->enableProfiler();

        $owner = UserFactory::createOne([
            'roles' => ['ROLE_USER', 'ROLE_PARTICIPANT'],
            'locale' => 'de',
        ]);
        $createdBy = UserFactory::createOne();
        $state = StateFactory::createOne();
        $dispatch = DispatchAreaFactory::createOne();

        $hospital = HospitalFactory::createOne([
            'name' => 'Krankenhaus Choices',
            'owner' => $owner,
            'createdBy' => $createdBy,
            'state' => $state,
            'dispatchArea' => $dispatch,
        ]);

        $client->loginUser($owner);
        $client->request(Request::METHOD_GET, '/hospitals/'.$hospital->getId().'/edit');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Städtischer Standort');
        self::assertSelectorTextContains('body', 'Basisversorgung');
        self::assertSelectorTextContains('body', 'Klein');

        $this->assertNoMissingTranslations($client->getProfile());
    }

    /**
     * Who may edit is decided by HospitalVoter (HospitalVoterTest); both edit pages ask it.
     *
     * @param list<string> $roles
     */
    #[DataProvider('editAccessProvider')]
    public function testAnEditPageIsOnlyOpenToTheOwnerAndAdministrators(array $roles, string $page, int $status): void
    {
        $client = self::createClient();
        StateFactory::createOne();
        DispatchAreaFactory::createOne();
        $hospital = HospitalFactory::createOne(['owner' => UserFactory::createOne(['username' => 'hospital-owner', 'roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']])]);
        $client->loginUser(UserFactory::createOne(['username' => 'visitor', 'roles' => $roles]));

        $client->request(Request::METHOD_GET, '/hospitals/'.$hospital->getId().$page);

        self::assertResponseStatusCodeSame($status);
    }

    /**
     * @return array<string, array{roles: list<string>, page: string, status: int}>
     */
    public static function editAccessProvider(): array
    {
        return [
            'another participant, general data' => ['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT'], 'page' => '/edit', 'status' => 403],
            'another participant, address' => ['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT'], 'page' => '/edit/address', 'status' => 403],
            'an administrator, general data' => ['roles' => ['ROLE_USER', 'ROLE_ADMIN'], 'page' => '/edit', 'status' => 200],
            'an administrator, address' => ['roles' => ['ROLE_USER', 'ROLE_ADMIN'], 'page' => '/edit/address', 'status' => 200],
        ];
    }

    public function testOwnerParticipantCanEditHospitalGeneralData(): void
    {
        $client = self::createClient();

        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $createdBy = UserFactory::createOne();
        $state = StateFactory::createOne(['name' => 'Old State']);
        $otherState = StateFactory::createOne(['name' => 'New State']);
        $dispatch = DispatchAreaFactory::createOne(['name' => 'Old DA']);
        $otherDispatch = DispatchAreaFactory::createOne(['name' => 'New DA']);

        $hospital = HospitalFactory::createOne([
            'name' => 'Hospital Before Edit',
            'owner' => $owner,
            'createdBy' => $createdBy,
            'state' => $state,
            'dispatchArea' => $dispatch,
        ]);

        $client->loginUser($owner);
        $crawler = $client->request(Request::METHOD_GET, '/hospitals/'.$hospital->getId().'/edit');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Manage access', (string) $client->getResponse()->getContent());

        $form = $crawler->selectButton('Save changes')->form([
            'hospital_participant_edit[name]' => 'Hospital After Edit',
            'hospital_participant_edit[dispatchArea]' => (string) $otherDispatch->getId(),
            'hospital_participant_edit[state]' => (string) $otherState->getId(),
            'hospital_participant_edit[location]' => 'Urban',
            'hospital_participant_edit[tier]' => 'Basic',
            'hospital_participant_edit[size]' => 'Small',
            'hospital_participant_edit[beds]' => '123',
            'hospital_participant_edit[isParticipating]' => '1',
        ]);

        $client->submit($form);

        self::assertResponseRedirects('/explore/hospital/'.$hospital->getPublicIdString());

        /** @var Hospital|null $updatedHospital */
        $updatedHospital = self::getContainer()->get('doctrine')->getRepository(Hospital::class)->find($hospital->getId());
        self::assertNotNull($updatedHospital);
        self::assertSame('Hospital After Edit', $updatedHospital->getName());
        self::assertSame(123, $updatedHospital->getBeds());
    }

    public function testOwnerParticipantCanEditHospitalAddressData(): void
    {
        $client = self::createClient();

        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $createdBy = UserFactory::createOne();
        $state = StateFactory::createOne();
        $dispatch = DispatchAreaFactory::createOne();

        $hospital = HospitalFactory::createOne([
            'name' => 'Hospital Address Edit',
            'owner' => $owner,
            'createdBy' => $createdBy,
            'state' => $state,
            'dispatchArea' => $dispatch,
        ]);

        $client->loginUser($owner);
        $crawler = $client->request(Request::METHOD_GET, '/hospitals/'.$hospital->getId().'/edit/address');
        self::assertResponseIsSuccessful();

        $form = $crawler->selectButton('Save changes')->form([
            'hospital_participant_address_edit[address][street]' => 'New Street 1',
            'hospital_participant_address_edit[address][postalCode]' => '12345',
            'hospital_participant_address_edit[address][city]' => 'New City',
            'hospital_participant_address_edit[address][state]' => 'HS',
            'hospital_participant_address_edit[address][country]' => 'DE',
        ]);

        $client->submit($form);

        self::assertResponseRedirects('/explore/hospital/'.$hospital->getPublicIdString());

        /** @var Hospital|null $updatedHospital */
        $updatedHospital = self::getContainer()->get('doctrine')->getRepository(Hospital::class)->find($hospital->getId());
        self::assertNotNull($updatedHospital);
        self::assertSame('New City', $updatedHospital->getAddress()->getCity());
        self::assertSame('New Street 1', $updatedHospital->getAddress()->getStreet());
    }

    /**
     * The owner chooses the submission rhythm on the general edit page and can clear it again; both changes are
     * audited (ADR 050). A new hospital starts without a rhythm.
     */
    public function testOwnerChoosesAndClearsTheSubmissionRhythm(): void
    {
        $client = self::createClient();

        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $hospital = HospitalFactory::createOne([
            'name' => 'Hospital Rhythm',
            'owner' => $owner,
            'createdBy' => UserFactory::createOne(),
            'state' => StateFactory::createOne(),
            'dispatchArea' => DispatchAreaFactory::createOne(),
        ]);
        $hospitalId = (int) $hospital->getId();
        self::assertNull($this->findHospital($hospitalId)->getSubmissionRhythm());

        $client->loginUser($owner);
        $crawler = $client->request(Request::METHOD_GET, '/hospitals/'.$hospitalId.'/edit');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('label[for="hospital_participant_edit_submissionRhythm"]', 'Submission rhythm');
        self::assertSelectorTextContains('#hospital_participant_edit_submissionRhythm option[value=""]', 'Not chosen');

        $client->submit($crawler->selectButton('Save changes')->form([
            'hospital_participant_edit[submissionRhythm]' => 'quarterly',
        ]));
        self::assertResponseRedirects('/explore/hospital/'.$hospital->getPublicIdString());
        self::assertSame(SubmissionRhythm::Quarterly, $this->findHospital($hospitalId)->getSubmissionRhythm());

        $crawler = $client->request(Request::METHOD_GET, '/hospitals/'.$hospitalId.'/edit');
        $client->submit($crawler->selectButton('Save changes')->form([
            'hospital_participant_edit[submissionRhythm]' => '',
        ]));
        self::assertResponseRedirects();
        self::assertNull($this->findHospital($hospitalId)->getSubmissionRhythm());

        $changes = array_map(
            static fn (AuditEntry $entry): mixed => $entry->getChanges()['submissionRhythm'] ?? null,
            self::getContainer()->get('doctrine')->getRepository(AuditEntry::class)->findBy(
                ['entityClass' => Hospital::class, 'entityId' => (string) $hospitalId, 'intent' => 'hospital.participant.updated'],
                ['id' => 'ASC'],
            ),
        );
        self::assertSame([['old' => null, 'new' => 'quarterly'], ['old' => 'quarterly', 'new' => null]], $changes);
    }

    /**
     * The hospital page names the rhythm only for those who may change it.
     */
    public function testHospitalPageShowsTheSubmissionRhythmOnlyToEditors(): void
    {
        $client = self::createClient();

        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $hospital = HospitalFactory::createOne([
            'owner' => $owner,
            'createdBy' => UserFactory::createOne(),
            'state' => StateFactory::createOne(),
            'dispatchArea' => DispatchAreaFactory::createOne(),
            'submissionRhythm' => SubmissionRhythm::Yearly,
        ]);

        $client->loginUser($owner);
        $client->request(Request::METHOD_GET, '/explore/hospital/'.$hospital->getPublicIdString());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#hospital-submission-rhythm', 'Yearly');

        $client->loginUser(UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]));
        $client->request(Request::METHOD_GET, '/explore/hospital/'.$hospital->getPublicIdString());
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('#hospital-submission-rhythm');
    }

    private function findHospital(int $id): Hospital
    {
        $em = self::getContainer()->get('doctrine')->getManager();
        $em->clear();
        $hospital = $em->getRepository(Hospital::class)->find($id);
        self::assertInstanceOf(Hospital::class, $hospital);

        return $hospital;
    }
}
