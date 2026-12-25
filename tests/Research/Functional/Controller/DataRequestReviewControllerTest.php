<?php

declare(strict_types=1);

namespace App\Tests\Research\Functional\Controller;

use App\Research\Application\DataRequest\DataRequestDraft;
use App\Research\Application\DataRequest\DataRequestReviewService;
use App\Research\Application\DataRequest\DataRequestService;
use App\Research\Domain\Entity\DataRequest;
use App\Research\Domain\Enum\DataRequestStatus;
use App\Research\Domain\Enum\VoteChoice;
use App\Research\Infrastructure\Repository\DataRequestRepository;
use App\Research\UI\Http\Controller\DataRequest\ReviewDataRequestController;
use App\Tests\Support\Security\CsrfTokens;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * The formal check and the vote on the request page (#1635, ADR 045): the forms, who may use them and which votes a
 * reader sees. Opening the round and approving through the forms is in RequestDataExtractStoryTest; outcomes and
 * refusals are in DataRequestReviewServiceTest.
 */
#[ResetDatabase]
final class DataRequestReviewControllerTest extends WebTestCase
{
    use CsrfTokens;

    /**
     * Who is refused when opening the round of a submitted request.
     *
     * @return iterable<string, array{\Closure(User): User, bool, bool, int}>
     */
    public static function refusedOpenings(): iterable
    {
        yield 'the applicant, a Board member, on their own request' => [static fn (User $applicant): User => $applicant, true, true, 403];
        yield 'a Board member with an invalid token' => [static fn (): User => UserFactory::new()->asBoardMember()->create(), false, true, 403];
        yield 'an unknown request' => [static fn (): User => UserFactory::new()->asBoardMember()->create(), true, false, 404];
    }

    /** Opening the round through the form is also part of RequestDataExtractStoryTest. */
    public function testTheFormalCheckFormOpensTheRound(): void
    {
        $client = self::createClient();
        [$member] = $this->board();
        $request = $this->submittedRequest();
        $client->loginUser($member);
        $form = $client->request(Request::METHOD_GET, $this->url($request))->filter('[data-testid="data-request-open-round"]')->form();

        $client->submit($form);

        self::assertResponseRedirects($this->url($request));
        self::assertSame(DataRequestStatus::InReview, $this->reload($request)->getStatus());
    }

    public function testTheVoteFormRecordsTheChoiceAndTheReason(): void
    {
        $client = self::createClient();
        [$member] = $this->board();
        $request = $this->inReview();
        $client->loginUser($member);
        $form = $client->request(Request::METHOD_GET, $this->url($request))->filter('[data-testid="data-request-vote"]')->form();
        $form['choice']->setValue(VoteChoice::Revision->value);
        $form['message']->setValue('Coarser age groups, please.');

        $client->submit($form);

        self::assertResponseRedirects($this->url($request));
        $reloaded = $this->reload($request);
        self::assertSame(VoteChoice::Revision, $reloaded->getOpenRound()?->voteOf($member)?->getChoice());
        self::assertSame('Coarser age groups, please.', $reloaded->getTopLevelComments()[0]->getBody());
    }

    public function testParticipantsSeeTheRoundAndTheApplicantButNoSingleVotes(): void
    {
        $client = self::createClient();
        [$member] = $this->board();
        $request = $this->inReview(UserFactory::new()->asParticipant()->create(['username' => 'stroke-researcher']));
        $this->review()->castVote($member, $request, VoteChoice::Approve, 'Secret board reasoning');
        $client->loginUser(UserFactory::new()->asParticipant()->create());

        $crawler = $client->request(Request::METHOD_GET, $this->url($request));

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-testid="data-request-applicant"]', 'stroke-researcher');
        self::assertStringContainsString('1 of 2 votes cast', $crawler->filter('[data-testid="data-request-round"]')->text());
        self::assertCount(1, $crawler->filter('[data-testid="data-request-voter"]'), 'participants see who voted');
        self::assertSelectorNotExists('[data-testid="data-request-voter"][data-choice]', 'but not how');
        self::assertStringNotContainsString('Secret board reasoning', $crawler->filter('body')->text());
        self::assertSelectorNotExists('[data-testid="data-request-vote-form"]');
        self::assertSelectorNotExists('[data-testid="admin-object-id"]');
    }

    /**
     * @param \Closure(User): User $actor
     */
    #[DataProvider('refusedOpenings')]
    public function testOpeningTheRoundIsRefused(\Closure $actor, bool $validToken, bool $known, int $status): void
    {
        $client = self::createClient();
        $this->board();
        $applicant = UserFactory::new()->asBoardMember()->create();
        $request = $this->submittedRequest($applicant);
        $client->loginUser($actor($applicant));
        $token = $validToken ? $this->csrfToken($client, ReviewDataRequestController::CSRF_PREFIX.'open_'.$request->getPublicIdString()) : 'wrong';

        $client->request(Request::METHOD_POST, ($known ? $this->url($request) : '/requests/data/00000000-0000-4000-8000-000000000000').'/review/open', ['_token' => $token]);

        self::assertResponseStatusCodeSame($status);
    }

    public function testTheReturnFormHandsTheRequestBackWithTheMessage(): void
    {
        $client = self::createClient();
        $admin = UserFactory::new()->asAdmin()->create();
        $request = $this->submittedRequest();
        $client->loginUser($admin);
        $form = $client->request(Request::METHOD_GET, $this->url($request))->filter('[data-testid="data-request-return"]')->form();
        $form['message']->setValue('Please name the variables.');

        $client->submit($form);

        $reloaded = $this->reload($request);
        self::assertSame(DataRequestStatus::Returned, $reloaded->getStatus());
        self::assertSame('Please name the variables.', $reloaded->getHandbackMessage());
    }

    public function testTheResolveFormRestartsTheVote(): void
    {
        $client = self::createClient();
        [$member] = $this->board();
        $admin = UserFactory::new()->asAdmin()->create();
        $request = $this->inReview();
        $this->review()->castVote($member, $request, VoteChoice::Veto, 'The ethics vote is missing.');
        $client->loginUser($admin);
        $form = $client->request(Request::METHOD_GET, $this->url($request))->filter('[data-testid="data-request-resolve"]')->form();
        $form['resolution']->setValue('restart');

        $client->submit($form);

        $reloaded = $this->reload($request);
        self::assertSame(DataRequestStatus::InReview, $reloaded->getStatus());
        self::assertCount(2, $reloaded->getRounds());
    }

    public function testABoardMemberDeclaresAConflictOfInterestThroughTheForm(): void
    {
        $client = self::createClient();
        [$member] = $this->board();
        $request = $this->submittedRequest();
        $client->loginUser($member);
        $form = $client->request(Request::METHOD_GET, $this->url($request))->filter('[data-testid="data-request-exclude-self"]')->form();
        $form['message']->setValue('I co-author the project.');

        $client->submit($form);

        self::assertResponseRedirects();
        self::assertTrue($this->reload($request)->isExcluded($member));
    }

    public function testAVetoWithoutAReasonIsRefusedWithAMessage(): void
    {
        $client = self::createClient();
        [$member] = $this->board();
        $request = $this->inReview();
        $client->loginUser($member);
        $form = $client->request(Request::METHOD_GET, $this->url($request))->filter('[data-testid="data-request-vote"]')->form();
        $form['choice']->setValue(VoteChoice::Veto->value);

        $client->submit($form);

        $client->followRedirect();
        self::assertSelectorTextContains('.messages', 'Please give a reason.');
        self::assertSame(DataRequestStatus::InReview, $this->reload($request)->getStatus());
    }

    public function testAnAdministratorExcludesABoardMemberThroughTheForm(): void
    {
        $client = self::createClient();
        [$member] = $this->board();
        $request = $this->submittedRequest();
        $client->loginUser(UserFactory::new()->asAdmin()->create());
        $form = $client->request(Request::METHOD_GET, $this->url($request))->filter('[data-testid="data-request-exclude-member"]')->form();
        $form['member']->setValue((string) $member->getId());
        $form['message']->setValue('Same department as the applicant.');

        $client->submit($form);

        self::assertTrue($this->reload($request)->isExcluded($member));
    }

    public function testAdministratorsSeeTheIdAndTheFormalCheck(): void
    {
        $client = self::createClient();
        $request = $this->submittedRequest();
        $client->loginUser(UserFactory::new()->asAdmin()->create());

        $client->request(Request::METHOD_GET, $this->url($request));

        self::assertSelectorTextContains('[data-testid="admin-object-id"]', (string) $request->getId());
        self::assertSelectorExists('[data-testid="data-request-actions"] [data-testid="data-request-check"]');
    }

    public function testTheApplicantSeesTheReturnMessageAndMayEditButNotSubmit(): void
    {
        $client = self::createClient();
        $applicant = UserFactory::new()->asParticipant()->create();
        $request = $this->submittedRequest($applicant);
        $this->review()->returnRequest(UserFactory::new()->asAdmin()->create(), $request, 'Please name the variables.');
        $client->loginUser($applicant);

        $client->request(Request::METHOD_GET, $this->url($request));

        self::assertSelectorTextContains('[data-testid="data-request-handback"]', 'Please name the variables.');
        self::assertSelectorExists('[data-testid="data-request-edit"]');
        self::assertSelectorNotExists('[data-testid="data-request-submit"]', 'the next version needs a change first');
    }

    public function testABoardMemberCannotExcludeSomeoneElse(): void
    {
        $client = self::createClient();
        [$member, $other] = $this->board();
        $request = $this->submittedRequest();
        $client->loginUser($member);

        $client->request(Request::METHOD_POST, $this->url($request).'/review/exclude', [
            'member' => $other->getId(),
            'message' => 'x',
            '_token' => $this->csrfToken($client, ReviewDataRequestController::CSRF_PREFIX.'exclude_'.$request->getPublicIdString()),
        ]);

        self::assertResponseStatusCodeSame(403);
    }

    /**
     * Two Board members.
     *
     * @return array{User, User}
     */
    private function board(): array
    {
        return [UserFactory::new()->asBoardMember()->create(), UserFactory::new()->asBoardMember()->create()];
    }

    /** A submitted request whose round an administrator opened; call board() first. */
    private function inReview(?User $applicant = null): DataRequest
    {
        $request = $this->submittedRequest($applicant);
        $this->review()->openRound(UserFactory::new()->asAdmin()->create(), $request);

        return $request;
    }

    private function review(): DataRequestReviewService
    {
        return self::getContainer()->get(DataRequestReviewService::class);
    }

    private function submittedRequest(?User $applicant = null): DataRequest
    {
        $applicant ??= UserFactory::new()->asParticipant()->create();
        $draft = new DataRequestDraft();
        $draft->title = 'Stroke pathways';
        $draft->summary = 'Summary';
        $draft->institution = 'University';
        $draft->purpose = 'Purpose';
        $draft->periodFrom = new \DateTimeImmutable('2024-01-01');
        $draft->periodTo = new \DateTimeImmutable('2024-12-31');
        $draft->population = 'All allocations';
        $draft->variables = 'Month';
        $draft->granularity = 'Month';
        $draft->recipients = 'Team';
        $draft->description = 'Description';
        $draft->dataNeeds = 'Data needs';
        $draft->responsiblePersons = 'Dr. A';
        $draft->conflictsOfInterest = 'none';
        $draft->ethics = 'Not needed';

        $service = self::getContainer()->get(DataRequestService::class);
        $request = $service->createDraft($applicant, $draft);
        $service->submit($applicant, $request);

        return $request;
    }

    private function reload(DataRequest $request): DataRequest
    {
        self::getContainer()->get('doctrine')->getManager()->clear();
        $reloaded = self::getContainer()->get(DataRequestRepository::class)->findOneByPublicId($request->getPublicIdString());
        self::assertInstanceOf(DataRequest::class, $reloaded);

        return $reloaded;
    }

    private function url(DataRequest $request): string
    {
        return '/requests/data/'.$request->getPublicIdString();
    }
}
