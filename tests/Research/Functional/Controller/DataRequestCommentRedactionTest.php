<?php

declare(strict_types=1);

namespace App\Tests\Research\Functional\Controller;

use App\Research\Application\DataRequest\DataRequestCommentService;
use App\Research\Application\DataRequest\DataRequestDraft;
use App\Research\Application\DataRequest\DataRequestService;
use App\Research\Domain\Entity\DataRequest;
use App\Research\Domain\Entity\DataRequestComment;
use App\Research\Domain\Enum\Visibility;
use App\Research\Infrastructure\Repository\DataRequestRepository;
use App\Tests\Support\Security\PasswordLogin;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * "Redact" on a comment of a data extract request (ADR 052, section 6): only administrators see and use it, the
 * removed text is kept in no audit entry afterwards, and the comment shows a note. The shared audit mechanism is
 * covered in detail by `PostCommentRedactorTest` (Content).
 */
#[ResetDatabase]
final class DataRequestCommentRedactionTest extends WebTestCase
{
    use Factories;

    private const string PHONE = '0171 5550123';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = self::createClient();
    }

    public function testAdministratorsSeeTheActionAndBoardMembersDoNot(): void
    {
        [$request] = $this->requestWithComment();

        PasswordLogin::loginUser($this->client, UserFactory::new()->asBoardMember()->create());
        $this->client->request(Request::METHOD_GET, $this->url($request));
        self::assertSelectorNotExists('[data-testid="data-request-comment-redact"]');

        PasswordLogin::loginUser($this->client, UserFactory::new()->asAdmin()->create());
        $this->client->request(Request::METHOD_GET, $this->url($request));
        self::assertSelectorExists('[data-testid="data-request-comment-redact"]');
    }

    public function testTheRedactionKeepsTheRemovedTextOutOfTheAuditLogAndShowsANote(): void
    {
        [$request, $comment] = $this->requestWithComment();
        $connection = self::getContainer()->get(Connection::class);
        self::assertSame(1, $this->auditEntriesContaining($connection, self::PHONE));
        PasswordLogin::loginUser($this->client, UserFactory::new()->asAdmin()->create());
        $this->client->request(Request::METHOD_GET, $this->redactUrl($request, $comment));

        $this->client->submitForm('Redact comment', [
            'comment_redaction[text]' => 'Please add the period.',
            'comment_redaction[reason]' => 'contact_details',
        ]);

        self::assertResponseRedirects($this->url($request).'#comment-'.$comment->getId());
        self::assertSame(0, $this->auditEntriesContaining($connection, self::PHONE));
        $metadata = json_decode((string) $connection->fetchOne("SELECT metadata FROM audit_log WHERE intent = 'comment.redacted'"), true);
        self::assertSame(['reason' => 'contact_details', 'erased_entries' => 1], $metadata['intent_metadata']);

        $this->client->followRedirect();
        self::assertSelectorTextContains('[data-testid="data-request-comment"]', 'Please add the period.');
        self::assertSelectorTextContains('[data-testid="comment-redacted-note"]', 'Redacted by an administrator.');
    }

    public function testATooLongTextIsRefused(): void
    {
        [$request, $comment] = $this->requestWithComment();
        PasswordLogin::loginUser($this->client, UserFactory::new()->asAdmin()->create());
        $this->client->request(Request::METHOD_GET, $this->redactUrl($request, $comment));

        $this->client->submitForm('Redact comment', [
            'comment_redaction[text]' => str_repeat('x', 5001),
            'comment_redaction[reason]' => 'other',
        ]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(1, $this->auditEntriesContaining(self::getContainer()->get(Connection::class), self::PHONE));
    }

    public function testATextOfOnlySpacesIsRefused(): void
    {
        [$request, $comment] = $this->requestWithComment();
        PasswordLogin::loginUser($this->client, UserFactory::new()->asAdmin()->create());
        $this->client->request(Request::METHOD_GET, $this->redactUrl($request, $comment));

        $this->client->submitForm('Redact comment', [
            'comment_redaction[text]' => '   ',
            'comment_redaction[reason]' => 'other',
        ]);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('[data-testid="comment-redaction-form"]', 'This value should not be blank.');
        self::assertSame(1, $this->auditEntriesContaining(self::getContainer()->get(Connection::class), self::PHONE));
    }

    public function testBoardMembersCannotOpenThePageAndAWrongRequestIsNotFound(): void
    {
        [$request, $comment] = $this->requestWithComment();
        [$otherRequest] = $this->requestWithComment();

        PasswordLogin::loginUser($this->client, UserFactory::new()->asBoardMember()->create());
        $this->client->request(Request::METHOD_GET, $this->redactUrl($request, $comment));
        self::assertResponseStatusCodeSame(403);

        PasswordLogin::loginUser($this->client, UserFactory::new()->asAdmin()->create());
        $this->client->request(Request::METHOD_GET, $this->redactUrl($otherRequest, $comment));
        self::assertResponseStatusCodeSame(404);
    }

    /**
     * @return array{DataRequest, DataRequestComment}
     */
    private function requestWithComment(): array
    {
        $request = $this->submittedRequest(UserFactory::new()->asParticipant()->create());
        self::getContainer()->get(DataRequestCommentService::class)
            ->post(UserFactory::new()->asBoardMember()->create(), $request, 'Please add the period. Call me at '.self::PHONE.'.', Visibility::Public, null);
        $reloaded = self::getContainer()->get(DataRequestRepository::class)->findOneByPublicId($request->getPublicIdString());
        self::assertInstanceOf(DataRequest::class, $reloaded);
        $comment = $reloaded->getTopLevelComments()[0];

        return [$reloaded, $comment];
    }

    private function auditEntriesContaining(Connection $connection, string $text): int
    {
        return (int) $connection->fetchOne(
            'SELECT COUNT(*) FROM audit_log WHERE changes::text LIKE :text OR metadata::text LIKE :text',
            ['text' => '%'.$text.'%'],
        );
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

    private function url(DataRequest $request): string
    {
        return '/requests/data/'.$request->getPublicIdString();
    }

    private function redactUrl(DataRequest $request, DataRequestComment $comment): string
    {
        return $this->url($request).'/comments/'.$comment->getId().'/redact';
    }
}
