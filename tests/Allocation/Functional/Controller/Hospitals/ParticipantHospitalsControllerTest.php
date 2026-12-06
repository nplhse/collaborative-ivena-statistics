<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Functional\Controller\Hospitals;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Enum\SubmissionRhythm;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Shared\Infrastructure\Audit\Entity\AuditEntry;
use App\Tests\Support\Translation\AssertsNoMissingTranslations;
use App\User\Domain\Factory\UserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

#[ResetDatabase]
final class ParticipantHospitalsControllerTest extends WebTestCase
{
    use AssertsNoMissingTranslations;
    use ClockSensitiveTrait;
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
     * Who may edit is decided by HospitalVoter (HospitalVoterTest); every edit page asks it.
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
            'another participant, participation' => ['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT'], 'page' => '/edit/participation', 'status' => 403],
            'an administrator, participation' => ['roles' => ['ROLE_USER', 'ROLE_ADMIN'], 'page' => '/edit/participation', 'status' => 200],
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
     * The owner chooses the submission rhythm on the participation page and can clear it again; both changes are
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
        $crawler = $client->request(Request::METHOD_GET, '/hospitals/'.$hospitalId.'/edit/participation');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('label[for="hospital_participation_edit_submissionRhythm"]', 'Expected import rhythm');
        self::assertSelectorTextContains('#hospital_participation_edit_submissionRhythm option[value=""]', 'Not chosen');
        self::assertSame(
            ['Not chosen', 'Monthly (every month)', 'Quarterly (every 3 months)', 'Yearly (once a year)'],
            $crawler->filter('#hospital_participation_edit_submissionRhythm option')->each(static fn (Crawler $option): string => trim($option->text())),
        );

        $client->submit($crawler->selectButton('Save changes')->form([
            'hospital_participation_edit[submissionRhythm]' => 'quarterly',
        ]));
        self::assertResponseRedirects('/explore/hospital/'.$hospital->getPublicIdString());
        self::assertSame(SubmissionRhythm::Quarterly, $this->findHospital($hospitalId)->getSubmissionRhythm());

        $crawler = $client->request(Request::METHOD_GET, '/hospitals/'.$hospitalId.'/edit/participation');
        $client->submit($crawler->selectButton('Save changes')->form([
            'hospital_participation_edit[submissionRhythm]' => '',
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

    /**
     * The participation page shows since when the hospital takes part, and moving the participation switch there
     * keeps it editable.
     */
    public function testParticipationPageShowsTheStartAndSavesTheSwitch(): void
    {
        self::mockTime('2026-12-06 10:00:00');
        $client = self::createClient();

        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $hospital = HospitalFactory::createOne([
            'owner' => $owner,
            'createdBy' => UserFactory::createOne(),
            'state' => StateFactory::createOne(),
            'dispatchArea' => DispatchAreaFactory::createOne(),
            'isParticipating' => true,
            'participatingSince' => new \DateTimeImmutable('2025-03-17 09:30'),
        ]);
        $hospitalId = (int) $hospital->getId();

        $client->loginUser($owner);
        $crawler = $client->request(Request::METHOD_GET, '/hospitals/'.$hospitalId.'/edit/participation');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#hospital-participating-since', '17.03.2025');
        self::assertSelectorNotExists('#hospital_participant_edit_isParticipating');
        self::assertSelectorExists('#hospital-submission-reminder-hint a[href="/settings/notifications"]');
        self::assertSame(
            ['/hospitals/'.$hospitalId.'/edit', '/hospitals/'.$hospitalId.'/edit/participation', '/hospitals/'.$hospitalId.'/edit/address'],
            \array_slice($crawler->filter('.list-group a')->each(static fn (Crawler $link): ?string => $link->attr('href')), 0, 3),
        );

        $form = $crawler->selectButton('Save changes')->form();
        $switch = $form['hospital_participation_edit[isParticipating]'];
        self::assertInstanceOf(ChoiceFormField::class, $switch);
        $switch->untick();
        $client->submit($form);

        self::assertResponseRedirects();
        self::assertFalse($this->findHospital($hospitalId)->isParticipating());
    }

    /**
     * The reminder goes to the owner, so only the owner sees where to switch it; an administrator does not.
     */
    public function testReminderHintIsOnlyShownToTheOwner(): void
    {
        $client = self::createClient();
        $hospital = HospitalFactory::createOne([
            'owner' => UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]),
            'createdBy' => UserFactory::createOne(),
            'state' => StateFactory::createOne(),
            'dispatchArea' => DispatchAreaFactory::createOne(),
        ]);

        $client->loginUser(UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_ADMIN']]));
        $client->request(Request::METHOD_GET, '/hospitals/'.$hospital->getId().'/edit/participation');

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('#hospital-submission-reminder-hint');
    }

    /**
     * Uploads on 1 July, 1 August, 1 September and 1 October: gaps of 31, 31 and 30 days, usual cycle 31 days, which
     * suggests monthly (up to 45 days). Uploads every 91/92 days suggest quarterly (up to 182 days). Nothing is
     * preselected, and the hint is gone once a rhythm is chosen.
     *
     * @param list<string> $uploads
     */
    #[DataProvider('rhythmSuggestionProvider')]
    public function testParticipationPageSuggestsARhythmFromTheUploads(array $uploads, ?SubmissionRhythm $chosen, ?string $expected): void
    {
        self::mockTime('2026-11-01 10:00:00');
        $client = self::createClient();

        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $hospital = HospitalFactory::createOne([
            'owner' => $owner,
            'createdBy' => UserFactory::createOne(),
            'state' => StateFactory::createOne(),
            'dispatchArea' => DispatchAreaFactory::createOne(),
            'isParticipating' => true,
            'submissionRhythm' => $chosen,
        ]);
        foreach ($uploads as $day) {
            ImportFactory::createOne([
                'hospital' => $hospital,
                'createdAt' => new \DateTimeImmutable($day.' 09:00'),
                'status' => ImportStatus::COMPLETED,
                'type' => ImportType::ALLOCATION,
            ]);
        }

        $client->loginUser($owner);
        $crawler = $client->request(Request::METHOD_GET, '/hospitals/'.$hospital->getId().'/edit/participation');

        self::assertResponseIsSuccessful();
        if (null === $expected) {
            self::assertSelectorNotExists('#hospital-submission-rhythm-suggestion');
        } else {
            self::assertSelectorTextSame('#hospital-submission-rhythm-suggestion', $expected);
        }

        self::assertSame(
            $chosen instanceof SubmissionRhythm ? [$chosen->value] : [],
            $crawler->filter('#hospital_participation_edit_submissionRhythm option[selected]')->each(static fn (Crawler $option): ?string => $option->attr('value')),
        );
    }

    /**
     * @return array<string, array{list<string>, SubmissionRhythm|null, string|null}>
     */
    public static function rhythmSuggestionProvider(): array
    {
        $monthly = ['2026-07-01', '2026-08-01', '2026-09-01', '2026-10-01'];

        return [
            'monthly uploads' => [$monthly, null, 'Your imports recently came about every 31 days, a fitting rhythm would be monthly.'],
            'quarterly uploads' => [['2025-12-01', '2026-03-02', '2026-06-01', '2026-08-31'], null, 'Your imports recently came about every 91 days, a fitting rhythm would be quarterly.'],
            'too few uploads' => [['2026-09-01', '2026-10-01'], null, null],
            'rhythm already chosen' => [$monthly, SubmissionRhythm::Quarterly, null],
        ];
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
