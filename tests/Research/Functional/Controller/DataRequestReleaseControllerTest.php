<?php

declare(strict_types=1);

namespace App\Tests\Research\Functional\Controller;

use App\Research\Application\DataRequest\DataRequestDraft;
use App\Research\Application\DataRequest\DataRequestQueryService;
use App\Research\Application\DataRequest\DataRequestReleaseService;
use App\Research\Application\DataRequest\DataRequestReviewService;
use App\Research\Application\DataRequest\DataRequestService;
use App\Research\Domain\Entity\DataRequest;
use App\Research\Domain\Enum\QueryKind;
use App\Research\Domain\Enum\VoteChoice;
use App\Tests\Research\Integration\Export\ExportFixtureTrait;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Release, export and download on the request page (#1635, ADR 045).
 */
#[ResetDatabase]
final class DataRequestReleaseControllerTest extends WebTestCase
{
    use ExportFixtureTrait;
    use Factories;

    private const string TOTAL = 'SELECT count(*) AS allocations, array_agg(DISTINCT a.hospital_id) AS _hospital_ids FROM allocation a';
    private const string BY_LOCATION = 'SELECT h.location, count(*) AS allocations, array_agg(DISTINCT a.hospital_id) AS _hospital_ids FROM allocation a JOIN hospital h ON h.id = a.hospital_id GROUP BY h.location';

    public function testAnAdministratorReleasesAndTheApplicantDownloadsTheExport(): void
    {
        $client = self::createClient();
        $this->seedHospitals();
        $applicant = UserFactory::new()->asParticipant()->create();
        $admin = UserFactory::new()->asAdmin()->create();
        $request = $this->approvedWithQuery($applicant, $admin);

        $client->loginUser($admin);
        $crawler = $client->request(Request::METHOD_GET, $this->url($request));
        self::assertSelectorExists('[data-testid="data-request-export-connection"][data-state="writable"]', 'the test connection uses the application user');
        self::assertSelectorTextContains('[data-testid="data-request-release-queries"]', '1 group below the minimum');
        $form = $crawler->filter('[data-testid="data-request-release-submit"]')->form();
        $form['queries'][1]->untick();
        self::assertStringContainsString('pseudonymised', $form['conditions']->getValue(), 'pre-filled with the usual rules');
        $form['conditions']->setValue('Only for the approved purpose.');
        $client->submit($form);
        self::assertResponseRedirects($this->url($request).'#release');
        $crawler = $client->request(Request::METHOD_GET, $this->url($request));
        self::assertSelectorTextContains('[data-testid="data-request-release-excluded"]', 'by_location.csv');
        self::assertSelectorNotExists('[data-testid="data-request-release-form"]', 'one open release at a time');
        self::assertSelectorNotExists('[data-testid="data-request-export-start"]', 'only the recipient starts the export');

        $client->loginUser($applicant);
        $crawler = $client->request(Request::METHOD_GET, $this->url($request));
        self::assertSelectorTextContains('[data-testid="data-request-event"][data-event="released"]', 'left out: by_location');
        $start = $crawler->filter('[data-testid="data-request-export-start"]')->form();
        $accept = $start['accept_conditions'];
        self::assertInstanceOf(ChoiceFormField::class, $accept);
        $accept->untick();
        $client->submit($start);
        $crawler = $client->request(Request::METHOD_GET, $this->url($request));
        self::assertSelectorExists('[data-testid="data-request-export-start"]', 'nothing starts without accepting the conditions');
        $start = $crawler->filter('[data-testid="data-request-export-start"]')->form();
        $accept = $start['accept_conditions'];
        self::assertInstanceOf(ChoiceFormField::class, $accept);
        $accept->tick();
        $client->submit($start);
        $crawler = $client->request(Request::METHOD_GET, $this->url($request));
        self::assertSelectorExists('[data-testid="data-request-export-status"][data-status="available"]');
        self::assertSelectorTextContains('[data-testid="data-request-release-conditions-text"]', 'Only for the approved purpose.');
        self::assertSelectorExists('[data-testid="data-request-release-conditions-accepted"]');
        self::assertSelectorNotExists('[data-testid="data-request-export-record"]', 'the internal record is for administrators');
        self::assertSelectorNotExists('[data-testid="data-request-export-connection"]');

        $client->request(Request::METHOD_GET, (string) $crawler->filter('[data-testid="data-request-export-download"]')->attr('href'));
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/gzip');
        self::assertStringContainsString('data-request-'.$request->getId().'-release-1.tar.gz', (string) $client->getResponse()->headers->get('Content-Disposition'));

        $client->loginUser(UserFactory::new()->asBoardMember()->create());
        $client->request(Request::METHOD_GET, $this->url($request).'/releases/1/download');
        self::assertResponseStatusCodeSame(403, 'the Board sees the release but does not download');

        $client->loginUser(UserFactory::new()->asParticipant()->create());
        $client->request(Request::METHOD_GET, $this->url($request).'/releases/1/download');
        self::assertResponseStatusCodeSame(404, 'other participants do not see the release');

        $client->loginUser($admin);
        $client->request(Request::METHOD_GET, $this->url($request));
        self::assertSelectorTextContains('[data-testid="data-request-export-file"][data-file="total.csv"]', 'total.csv 1 5 5');
        self::assertSelectorExists('[data-testid="data-request-export-downloads"]');
    }

    public function testReleasingAndStartingNeedTheRightAndAValidToken(): void
    {
        $client = self::createClient();
        $applicant = UserFactory::new()->asParticipant()->create();
        $admin = UserFactory::new()->asAdmin()->create();
        $request = $this->approvedWithQuery($applicant, $admin);

        $client->loginUser($applicant);
        $client->request(Request::METHOD_POST, $this->url($request).'/releases', ['_token' => 'x']);
        self::assertResponseStatusCodeSame(403);

        $client->loginUser($admin);
        $client->request(Request::METHOD_POST, $this->url($request).'/releases', ['_token' => 'wrong']);
        self::assertResponseStatusCodeSame(403);
        $client->request(Request::METHOD_POST, $this->url($request).'/releases/1/start', ['_token' => 'x']);
        self::assertResponseStatusCodeSame(404, 'no such release');
    }

    public function testOnlyAnAdministratorTriesARunAgain(): void
    {
        $client = self::createClient();
        $this->seedHospitals();
        $applicant = UserFactory::new()->asParticipant()->create();
        $admin = UserFactory::new()->asAdmin()->create();
        $request = $this->approvedWithQuery($applicant, $admin);
        $releases = self::getContainer()->get(DataRequestReleaseService::class);
        $releases->start($applicant, $releases->release($admin, $request, false));
        $client->loginUser($applicant);

        $client->request(Request::METHOD_POST, $this->url($request).'/releases/1/retry', ['_token' => 'x']);

        self::assertResponseStatusCodeSame(403);
    }

    public function testAnAdministratorRevokesARelease(): void
    {
        $client = self::createClient();
        $applicant = UserFactory::new()->asParticipant()->create();
        $admin = UserFactory::new()->asAdmin()->create();
        $request = $this->approvedWithQuery($applicant, $admin);
        $client->loginUser($admin);
        $crawler = $client->request(Request::METHOD_GET, $this->url($request));
        $client->submit($crawler->filter('[data-testid="data-request-release-submit"]')->form());

        $crawler = $client->request(Request::METHOD_GET, $this->url($request));
        $form = $crawler->filter('[data-testid="data-request-release-revoke"]')->form();
        $form['reason']->setValue('Released too early.');
        $client->submit($form);

        $client->loginUser($applicant);
        $client->request(Request::METHOD_GET, $this->url($request));
        self::assertSelectorExists('[data-testid="data-request-release-status"][data-status="revoked"]');
        self::assertSelectorTextContains('[data-testid="data-request-release-ended"]', 'Released too early.');
        self::assertSelectorNotExists('[data-testid="data-request-export-start"]');
        self::assertSelectorNotExists('[data-testid="data-request-release-revoke-form"]', 'only administrators revoke');
    }

    private function approvedWithQuery(User $applicant, User $admin): DataRequest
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
        $member = UserFactory::new()->asBoardMember()->create();
        $review = self::getContainer()->get(DataRequestReviewService::class);
        $review->openRound($member, $request);
        $review->castVote($member, $request, VoteChoice::Approve, null);
        self::getContainer()->get(DataRequestQueryService::class)->add($admin, $request, 'total', 'All allocations.', QueryKind::Aggregated, self::TOTAL);
        $queries = self::getContainer()->get(DataRequestQueryService::class);
        $queries->add($admin, $request, 'by_location', 'Allocations per location.', QueryKind::Aggregated, self::BY_LOCATION);
        $by = $request->findQuery('by_location');
        if (null !== $by) {
            $queries->dryRun($admin, $by);
        }

        return $request;
    }

    private function url(DataRequest $request): string
    {
        return '/requests/data/'.$request->getPublicIdString();
    }
}
