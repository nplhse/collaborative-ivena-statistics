<?php

declare(strict_types=1);

namespace App\Tests\Research\Functional\Controller;

use App\Allocation\Domain\Entity\HospitalAssignmentRequest;
use App\Allocation\Domain\Enum\HospitalAssignmentReason;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Research\Application\DataRequest\DataRequestDraft;
use App\Research\Application\DataRequest\DataRequestService;
use App\Research\Domain\Entity\DataRequest;
use App\Research\Infrastructure\Repository\DataRequestRepository;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\DomCrawler\Form;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * The request pages of participants (#1635, ADR 045): who finds which request and which fields, the draft form and how
 * a refused step is told. Saving and submitting a draft through the form is in RequestDataExtractStoryTest; the rules
 * of the steps are in DataRequestServiceTest.
 */
#[ResetDatabase]
final class DataRequestControllerTest extends WebTestCase
{
    use Factories;

    private const array VALUES = [
        'title' => 'Stroke pathways in 2024',
        'summary' => 'Which hospitals receive stroke patients, by month.',
        'institution' => 'University of Example',
        'purpose' => 'Compare stroke allocations between hospital groups.',
        'periodFrom' => '2024-01-01',
        'periodTo' => '2024-12-31',
        'population' => 'Allocations with a stroke PZC',
        'variables' => 'Month, hospital group, PZC',
        'granularity' => 'Month and hospital group',
        'recipients' => 'Dr. Secret Recipient',
        'description' => 'Background and method.',
        'dataNeeds' => 'The PZC identifies stroke cases.',
        'responsiblePersons' => 'Prof. Responsible',
        'conflictsOfInterest' => 'none',
        'ethics' => 'Ethics vote 2024-17',
    ];

    /**
     * @return iterable<string, array{string}>
     */
    public static function pagesOfSomeoneElsesDraft(): iterable
    {
        yield 'the request page' => [''];
        yield 'the edit form' => ['/edit'];
    }

    #[DataProvider('pagesOfSomeoneElsesDraft')]
    public function testOthersDoNotFindSomeoneElsesDraft(string $page): void
    {
        $client = self::createClient();
        $request = $this->draft(UserFactory::new()->asParticipant()->create());
        $client->loginUser(UserFactory::new()->asParticipant()->create());

        $client->request(Request::METHOD_GET, $this->url($request).$page);

        self::assertResponseStatusCodeSame(404);
    }

    public function testAPlannedEnrichmentWithoutDetailsIsNotSaved(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::new()->asParticipant()->create());
        $form = $this->draftForm($client->request(Request::METHOD_GET, '/requests/data/new'));
        $enrichment = $form['data_request[enrichmentPlanned]'];
        self::assertInstanceOf(ChoiceFormField::class, $enrichment);
        $enrichment->tick();

        $client->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertSame([], self::getContainer()->get(DataRequestRepository::class)->findAll());
    }

    public function testParticipantsSeeOnlyTheVisibleFieldsOfASubmittedRequest(): void
    {
        $client = self::createClient();
        $request = $this->submitted(UserFactory::new()->asParticipant()->create());
        $client->loginUser(UserFactory::new()->asParticipant()->create());

        $crawler = $client->request(Request::METHOD_GET, $this->url($request));

        $page = $crawler->filter('body')->text();
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Month and hospital group', $page);
        self::assertStringNotContainsString('Dr. Secret Recipient', $page);
        self::assertStringNotContainsString('Prof. Responsible', $page);
        self::assertStringNotContainsString('Ethics vote 2024-17', $page);
        self::assertGreaterThan(0, $crawler->filter('[data-testid="data-request-hidden-field"]')->count());
        self::assertSelectorNotExists('[data-testid="data-request-withdraw"]');
    }

    public function testBoardMembersSeeTheInternalDetailsOfASubmittedRequest(): void
    {
        $client = self::createClient();
        $request = $this->submitted(UserFactory::new()->asParticipant()->create());
        $client->loginUser(UserFactory::new()->asBoardMember()->create());

        $crawler = $client->request(Request::METHOD_GET, $this->url($request));

        self::assertStringContainsString('Prof. Responsible', $crawler->filter('[data-testid="data-request-internal"]')->text());
        self::assertStringContainsString('Dr. Secret Recipient', $crawler->filter('[data-testid="data-request-scope"]')->text());
    }

    /**
     * Submitting someone else's request, and the own one with an invalid token.
     *
     * @return iterable<string, array{bool, string, int}>
     */
    public static function refusedSubmissions(): iterable
    {
        yield 'another participant' => [false, 'x', 404];
        yield 'the applicant with an invalid token' => [true, 'wrong', 403];
    }

    /**
     * Saving and submitting through the forms is also part of RequestDataExtractStoryTest; here it proves the
     * controllers on their own.
     */
    public function testTheNewDraftFormSavesTheDraftAndOpensIt(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::new()->asParticipant()->create());
        $form = $this->draftForm($client->request(Request::METHOD_GET, '/requests/data/new'));

        $client->submit($form);

        self::assertResponseRedirects($this->url($this->onlyRequest()));
    }

    public function testTheSubmitFormSubmitsTheDraft(): void
    {
        $client = self::createClient();
        $applicant = UserFactory::new()->asParticipant()->create();
        $request = $this->draft($applicant);
        $client->loginUser($applicant);
        $submit = $client->request(Request::METHOD_GET, $this->url($request))->filter('#data-request-submit-modal form')->form();

        $client->submit($submit);

        self::assertResponseRedirects($this->url($request));
        self::assertTrue($this->onlyRequest()->wasSubmitted());
    }

    #[DataProvider('refusedSubmissions')]
    public function testASubmissionIsRefused(bool $asApplicant, string $token, int $status): void
    {
        $client = self::createClient();
        $applicant = UserFactory::new()->asParticipant()->create();
        $request = $this->draft($applicant);
        $client->loginUser($asApplicant ? $applicant : UserFactory::new()->asParticipant()->create());

        $client->request(Request::METHOD_POST, $this->url($request).'/submit', ['_token' => $token]);

        self::assertResponseStatusCodeSame($status);
    }

    public function testTheListShowsTheSubmittedRequestsOfOthers(): void
    {
        $client = self::createClient();
        $this->submitted(UserFactory::new()->asParticipant()->create());
        $client->loginUser(UserFactory::new()->asParticipant()->create());

        $crawler = $client->request(Request::METHOD_GET, '/requests/data');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-testid="data-request-row"]'));
    }

    public function testUsersWithoutTheParticipantRoleCannotOpenTheList(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::new()->create());

        $client->request(Request::METHOD_GET, '/requests/data');

        self::assertResponseStatusCodeSame(403);
    }

    public function testMyRequestsListsBothKindsOfRequests(): void
    {
        $client = self::createClient();
        $applicant = UserFactory::new()->asParticipant()->create();
        $this->draft($applicant);
        $client->loginUser($applicant);

        $crawler = $client->request(Request::METHOD_GET, '/requests');

        self::assertResponseIsSuccessful();
        $sections = $crawler->filter('[data-testid="my-requests-section"]')->each(static fn (Crawler $node): string => (string) $node->attr('data-section'));
        self::assertSame(['hospital_assignment', 'data_request'], $sections);
        self::assertStringContainsString('Stroke pathways in 2024', $crawler->filter('[data-section="data_request"]')->text());
        self::assertCount(1, $crawler->filter('[data-section="hospital_assignment"] [data-testid="my-requests-empty"]'));
    }

    public function testMyRequestsListsHospitalAssignmentRequestsWithTheirStatus(): void
    {
        $client = self::createClient();
        $applicant = UserFactory::new()->asParticipant()->create();
        $client->loginUser($applicant);
        $hospital = HospitalFactory::createOne(['name' => 'Klinikum Süd']);
        $assignment = new HospitalAssignmentRequest($applicant, $hospital, null, HospitalAssignmentReason::DataSubmission, null, null, new \DateTimeImmutable('2026-11-20 09:00'));
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($assignment);
        $entityManager->flush();

        $crawler = $client->request(Request::METHOD_GET, '/requests');

        $entry = $crawler->filter('[data-section="hospital_assignment"] [data-testid="my-requests-entry"]');
        self::assertCount(1, $entry);
        self::assertStringContainsString('Klinikum Süd', $entry->text());
        self::assertStringContainsString('/hospitals/requests#request-'.$assignment->getPublicIdString(), (string) $entry->attr('href'));
    }

    public function testTheApplicantChangesADraftThroughTheForm(): void
    {
        $client = self::createClient();
        $applicant = UserFactory::new()->asParticipant()->create();
        $request = $this->draft($applicant);
        $client->loginUser($applicant);
        $form = $client->request(Request::METHOD_GET, $this->url($request).'/edit')->filter('[data-testid="data-request-save"]')->form();
        $form['data_request[title]']->setValue('Stroke pathways in 2024 and 2025');

        $client->submit($form);

        self::assertResponseRedirects($this->url($request));
        self::assertSame('Stroke pathways in 2024 and 2025', $this->onlyRequest()->getCurrentVersion()->getTitle());
    }

    public function testTheEditFormOfASubmittedVersionSendsTheApplicantBackWithAMessage(): void
    {
        $client = self::createClient();
        $applicant = UserFactory::new()->asParticipant()->create();
        $request = $this->submitted($applicant);
        $client->loginUser($applicant);

        $client->request(Request::METHOD_GET, $this->url($request).'/edit');

        self::assertResponseRedirects($this->url($request));
        $client->followRedirect();
        self::assertSelectorTextContains('.messages', 'This version can no longer be changed.');
    }

    public function testARefusedStepIsExplainedOnTheRequestPage(): void
    {
        $client = self::createClient();
        $applicant = UserFactory::new()->asParticipant()->create();
        $request = $this->draft($applicant);
        $client->loginUser($applicant);
        $withdraw = $client->request(Request::METHOD_GET, $this->url($request))->filter('#data-request-withdraw-modal form')->form();
        self::getContainer()->get(DataRequestService::class)->withdraw($applicant, $this->onlyRequest());

        $client->submit($withdraw);

        self::assertResponseRedirects($this->url($request));
        $client->followRedirect();
        self::assertSelectorTextContains('.messages', 'This step is not possible in the current state of the request.');
    }

    /**
     * The new-request form filled with the values of a complete draft.
     */
    private function draftForm(Crawler $crawler): Form
    {
        $form = $crawler->filter('[data-testid="data-request-save"]')->form();
        foreach (self::VALUES as $field => $value) {
            $form['data_request['.$field.']']->setValue($value);
        }

        return $form;
    }

    private function draft(User $applicant): DataRequest
    {
        $draft = new DataRequestDraft();
        $draft->title = self::VALUES['title'];
        $draft->summary = self::VALUES['summary'];
        $draft->institution = self::VALUES['institution'];
        $draft->purpose = self::VALUES['purpose'];
        $draft->periodFrom = new \DateTimeImmutable(self::VALUES['periodFrom']);
        $draft->periodTo = new \DateTimeImmutable(self::VALUES['periodTo']);
        $draft->population = self::VALUES['population'];
        $draft->variables = self::VALUES['variables'];
        $draft->granularity = self::VALUES['granularity'];
        $draft->recipients = self::VALUES['recipients'];
        $draft->description = self::VALUES['description'];
        $draft->dataNeeds = self::VALUES['dataNeeds'];
        $draft->responsiblePersons = self::VALUES['responsiblePersons'];
        $draft->conflictsOfInterest = self::VALUES['conflictsOfInterest'];
        $draft->ethics = self::VALUES['ethics'];

        return self::getContainer()->get(DataRequestService::class)->createDraft($applicant, $draft);
    }

    private function submitted(User $applicant): DataRequest
    {
        $request = $this->draft($applicant);
        self::getContainer()->get(DataRequestService::class)->submit($applicant, $request);

        return $request;
    }

    private function onlyRequest(): DataRequest
    {
        self::getContainer()->get('doctrine')->getManager()->clear();
        $requests = self::getContainer()->get(DataRequestRepository::class)->findAll();
        self::assertCount(1, $requests);

        return $requests[0];
    }

    private function url(DataRequest $request): string
    {
        return '/requests/data/'.$request->getPublicIdString();
    }
}
