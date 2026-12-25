<?php

declare(strict_types=1);

namespace App\Tests\Research\Functional\Controller;

use App\Research\Application\DataRequest\DataRequestCommentService;
use App\Research\Application\DataRequest\DataRequestDraft;
use App\Research\Application\DataRequest\DataRequestService;
use App\Research\Domain\Entity\DataRequest;
use App\Research\Domain\Enum\Visibility;
use App\Research\Infrastructure\Repository\DataRequestRepository;
use App\Research\UI\Http\Controller\DataRequest\CommentDataRequestController;
use App\Tests\Support\Security\CsrfTokens;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * Comments on the request page (#1635, ADR 045): the form, what a reader sees and who may post. Which levels each
 * reader reads and writes is in DataRequestAccessTest, the order of the timeline in DataRequestCommentServiceTest.
 */
#[ResetDatabase]
final class DataRequestCommentControllerTest extends WebTestCase
{
    use CsrfTokens;

    public function testABoardMemberPostsACommentThroughTheForm(): void
    {
        $client = self::createClient();
        $request = $this->submittedRequest(UserFactory::new()->asParticipant()->create());
        $client->loginUser(UserFactory::new()->asBoardMember()->create());
        $form = $client->request(Request::METHOD_GET, $this->url($request))->filter('[data-testid="data-request-comment-submit"]')->form();
        $form['body']->setValue('Board only.');
        $form['visibility']->setValue('internal');

        $client->submit($form);

        self::assertResponseRedirects($this->url($request).'#comments');
        $comments = $this->reload($request)->getTopLevelComments();
        self::assertCount(1, $comments);
        self::assertSame(Visibility::Internal, $comments[0]->getVisibility());
    }

    public function testAnEmptyCommentIsRefusedWithAMessage(): void
    {
        $client = self::createClient();
        $request = $this->submittedRequest(UserFactory::new()->asParticipant()->create());
        $client->loginUser(UserFactory::new()->asBoardMember()->create());
        $form = $client->request(Request::METHOD_GET, $this->url($request))->filter('[data-testid="data-request-comment-submit"]')->form();
        $form['body']->setValue(' ');

        $client->submit($form);

        $client->followRedirect();
        self::assertSelectorExists('.messages .alert-danger, .messages [class*="danger"]');
        self::assertSame([], $this->reload($request)->getTopLevelComments());
    }

    public function testTheApplicantSeesThePrivateAndPublicCommentsAndRepliesPrivatelyToAPrivateOne(): void
    {
        $client = self::createClient();
        $applicant = UserFactory::new()->asParticipant()->create();
        $member = UserFactory::new()->asBoardMember()->create();
        $request = $this->submittedRequest($applicant);
        $comments = self::getContainer()->get(DataRequestCommentService::class);
        $comments->post($member, $request, 'Question to the applicant.', Visibility::Private, null);
        $comments->post($member, $request, 'Board only.', Visibility::Internal, null);
        $comments->post($member, $request, 'Public question.', Visibility::Public, null);
        $client->loginUser($applicant);

        $crawler = $client->request(Request::METHOD_GET, $this->url($request));

        self::assertSame(['private', 'public'], $this->levels($crawler));
        $replyLevels = $crawler->filter('[data-testid="data-request-reply-form"]')->first()->filter('input[name="visibility"]')->each(static fn (Crawler $input): string => (string) $input->attr('value'));
        self::assertSame(['private'], $replyLevels, 'a reply to the private comment stays private');
    }

    /**
     * @return iterable<string, array{\Closure(): User, bool, bool, int}>
     */
    public static function refusedPosts(): iterable
    {
        yield 'a participant without the right to comment' => [static fn (): User => UserFactory::new()->asParticipant()->create(), true, true, 403];
        yield 'a Board member with an invalid token' => [static fn (): User => UserFactory::new()->asBoardMember()->create(), false, true, 403];
        yield 'an unknown request' => [static fn (): User => UserFactory::new()->asBoardMember()->create(), true, false, 404];
    }

    /**
     * @param \Closure(): User $author
     */
    #[DataProvider('refusedPosts')]
    public function testACommentIsRefused(\Closure $author, bool $validToken, bool $known, int $status): void
    {
        $client = self::createClient();
        $request = $this->submittedRequest(UserFactory::new()->asParticipant()->create());
        $client->loginUser($author());
        $token = $validToken ? $this->csrfToken($client, CommentDataRequestController::CSRF_PREFIX.$request->getPublicIdString()) : 'wrong';

        $client->request(Request::METHOD_POST, ($known ? $this->url($request) : '/requests/data/00000000-0000-4000-8000-000000000000').'/comments', ['body' => 'Hi', 'visibility' => 'public', '_token' => $token]);

        self::assertResponseStatusCodeSame($status);
    }

    /**
     * @return list<string>
     */
    private function levels(Crawler $crawler): array
    {
        return $crawler->filter('[data-testid="data-request-comment"] [data-testid="data-request-visibility"]')->each(static fn (Crawler $badge): string => (string) $badge->attr('data-visibility'));
    }

    private function submittedRequest(User $applicant): DataRequest
    {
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
