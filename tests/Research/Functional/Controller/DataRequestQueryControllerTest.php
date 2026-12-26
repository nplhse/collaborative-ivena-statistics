<?php

declare(strict_types=1);

namespace App\Tests\Research\Functional\Controller;

use App\Research\Application\DataRequest\DataRequestDraft;
use App\Research\Application\DataRequest\DataRequestQueryService;
use App\Research\Application\DataRequest\DataRequestReviewService;
use App\Research\Application\DataRequest\DataRequestService;
use App\Research\Domain\Entity\DataRequest;
use App\Research\Domain\Entity\DataRequestQuery;
use App\Research\Domain\Enum\QueryKind;
use App\Research\Domain\Enum\VoteChoice;
use App\Research\Infrastructure\Repository\DataRequestRepository;
use App\Research\UI\Http\Controller\DataRequest\ManageDataRequestQueryController;
use App\Tests\Support\Security\CsrfTokens;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * Administrators write export queries on an approved request; everyone who may see the request reads the SQL
 * (#1635, ADR 045). Adding a query through the form is in RequestDataExtractStoryTest, the check and the dry run in
 * DataRequestQueryServiceTest.
 */
#[ResetDatabase]
final class DataRequestQueryControllerTest extends WebTestCase
{
    use CsrfTokens;

    private const string BLOCKED = 'SELECT h.name, array_agg(DISTINCT h.id) AS _hospital_ids FROM hospital h GROUP BY h.name';
    private const string SQL = 'SELECT h.location, count(*) AS allocations, array_agg(DISTINCT a.hospital_id) AS _hospital_ids FROM allocation a JOIN hospital h ON h.id = a.hospital_id GROUP BY h.location';

    public function testAdministratorsSeeTheCheckOfEachQueryAndTheDryRun(): void
    {
        $client = self::createClient();
        $admin = UserFactory::new()->asAdmin()->create();
        $request = $this->approvedRequest();
        $queries = self::getContainer()->get(DataRequestQueryService::class);
        $queries->add($admin, $request, 'allocations_by_location', 'Allocations per hospital location.', QueryKind::Aggregated, self::SQL);
        $queries->dryRun($admin, $this->query($request, 'allocations_by_location'));
        $queries->add($admin, $request, 'names', 'Hospital names.', QueryKind::Aggregated, self::BLOCKED);
        $client->loginUser($admin);

        $crawler = $client->request(Request::METHOD_GET, $this->url($request));

        self::assertSelectorTextContains('[data-query="allocations_by_location"] [data-testid="data-request-query-check"]', 'Allowlist check passed.');
        self::assertSelectorTextContains('[data-testid="data-request-dry-run"]', '0 rows from 0 hospitals');
        self::assertSelectorTextContains('[data-query="names"] [data-testid="data-request-query-check"]', 'The column hospital.name is blocked.');
        self::assertNotNull($crawler->filter('[data-query="names"] [data-testid="data-request-query-dry-run"]')->attr('disabled'), 'a refused query cannot run');
    }

    public function testAnAdministratorStartsTheDryRunThroughTheForm(): void
    {
        $client = self::createClient();
        $admin = UserFactory::new()->asAdmin()->create();
        $request = $this->approvedRequest();
        self::getContainer()->get(DataRequestQueryService::class)->add($admin, $request, 'allocations_by_location', 'Allocations per hospital location.', QueryKind::Aggregated, self::SQL);
        $client->loginUser($admin);
        $form = $client->request(Request::METHOD_GET, $this->url($request))->filter('[data-testid="data-request-query-dry-run"]')->form();

        $client->submit($form);

        self::assertResponseRedirects($this->url($request).'#queries');
        self::assertNotNull($this->query($this->reload($request), 'allocations_by_location')->getCurrentVersion()->getDryRun());
    }

    public function testParticipantsReadTheSqlButNotTheCheck(): void
    {
        $client = self::createClient();
        $request = $this->approvedRequest();
        self::getContainer()->get(DataRequestQueryService::class)->add(UserFactory::new()->asAdmin()->create(), $request, 'allocations_by_location', 'Allocations per hospital location.', QueryKind::Aggregated, self::SQL);
        $client->loginUser(UserFactory::new()->asParticipant()->create());

        $crawler = $client->request(Request::METHOD_GET, $this->url($request));

        self::assertStringContainsString('_hospital_ids', $crawler->filter('[data-testid="data-request-query-sql"]')->text());
        self::assertSelectorNotExists('[data-testid="data-request-query-check"]');
        self::assertSelectorNotExists('[data-testid="data-request-query-add-form"]');
    }

    /**
     * Administrator posts that are refused.
     *
     * @return iterable<string, array{string, bool, int}>
     */
    public static function refusedAdministratorPosts(): iterable
    {
        yield 'an unknown request' => ['unknown', true, 404];
        yield 'a request that is not approved' => ['submitted', true, 403];
        yield 'an invalid token' => ['approved', false, 403];
    }

    /** Adding a query through the form is also part of RequestDataExtractStoryTest. */
    public function testAnAdministratorAddsAQueryThroughTheForm(): void
    {
        $client = self::createClient();
        $request = $this->approvedRequest();
        $client->loginUser(UserFactory::new()->asAdmin()->create());
        $form = $client->request(Request::METHOD_GET, $this->url($request))->filter('[data-testid="data-request-query-add"]')->form();
        $form['name']->setValue('allocations_by_location');
        $form['description']->setValue('Allocations per hospital location.');
        $form['sql']->setValue(self::SQL);

        $client->submit($form);

        self::assertResponseRedirects($this->url($request).'#queries');
        self::assertCount(1, $this->reload($request)->getQueries());
    }

    public function testARevisionWithoutSqlIsRefusedWithAMessage(): void
    {
        $client = self::createClient();
        $admin = UserFactory::new()->asAdmin()->create();
        $request = $this->approvedRequest();
        self::getContainer()->get(DataRequestQueryService::class)->add($admin, $request, 'total', 'Total.', QueryKind::Aggregated, self::SQL);
        $client->loginUser($admin);
        $form = $client->request(Request::METHOD_GET, $this->url($request))->filter('[data-testid="data-request-query-revise"]')->form();
        $form['sql']->setValue(' ');

        $client->submit($form);

        $client->followRedirect();
        self::assertSelectorExists('.messages');
        self::assertCount(1, $this->query($this->reload($request), 'total')->getVersions());
    }

    #[DataProvider('refusedAdministratorPosts')]
    public function testAnAdministratorPostIsRefused(string $state, bool $validToken, int $status): void
    {
        $client = self::createClient();
        $publicIds = [
            'unknown' => '00000000-0000-4000-8000-000000000000',
            'submitted' => $this->submittedRequest(UserFactory::new()->asParticipant()->create())->getPublicIdString(),
            'approved' => $this->approvedRequest()->getPublicIdString(),
        ];
        $client->loginUser(UserFactory::new()->asAdmin()->create());
        $token = $validToken ? $this->csrfToken($client, ManageDataRequestQueryController::CSRF_PREFIX.$publicIds[$state]) : 'wrong';

        $client->request(Request::METHOD_POST, '/requests/data/'.$publicIds[$state].'/queries/add', ['_token' => $token]);

        self::assertResponseStatusCodeSame($status);
    }

    public function testBoardMembersDoNotManageQueries(): void
    {
        $client = self::createClient();
        $request = $this->approvedRequest();
        $client->loginUser(UserFactory::new()->asBoardMember()->create());

        $client->request(Request::METHOD_POST, $this->url($request).'/queries/add', [
            '_token' => $this->csrfToken($client, ManageDataRequestQueryController::CSRF_PREFIX.$request->getPublicIdString()),
        ]);

        self::assertResponseStatusCodeSame(403);
    }

    private function query(DataRequest $request, string $name): DataRequestQuery
    {
        $query = $request->findQuery($name);
        self::assertInstanceOf(DataRequestQuery::class, $query);

        return $query;
    }

    private function reload(DataRequest $request): DataRequest
    {
        self::getContainer()->get('doctrine')->getManager()->clear();
        $reloaded = self::getContainer()->get(DataRequestRepository::class)->findOneByPublicId($request->getPublicIdString());
        self::assertInstanceOf(DataRequest::class, $reloaded);

        return $reloaded;
    }

    private function approvedRequest(): DataRequest
    {
        $request = $this->submittedRequest(UserFactory::new()->asParticipant()->create());
        $member = UserFactory::new()->asBoardMember()->create();
        $review = self::getContainer()->get(DataRequestReviewService::class);
        $review->openRound($member, $request);
        $review->castVote($member, $request, VoteChoice::Approve, null);

        return $request;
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
}
