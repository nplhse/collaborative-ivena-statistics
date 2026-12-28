<?php

declare(strict_types=1);

namespace App\Tests\Research\Functional\Controller;

use App\Research\Application\DataRequest\DataRequestDraft;
use App\Research\Application\DataRequest\DataRequestQueryService;
use App\Research\Application\DataRequest\DataRequestReleaseService;
use App\Research\Application\DataRequest\DataRequestReviewService;
use App\Research\Application\DataRequest\DataRequestService;
use App\Research\Domain\Entity\DataRequest;
use App\Research\Domain\Entity\DataRequestExportRun;
use App\Research\Domain\Enum\QueryKind;
use App\Research\Domain\Enum\ReleaseStatus;
use App\Research\Domain\Enum\VoteChoice;
use App\Research\Infrastructure\Repository\DataRequestRepository;
use App\Research\UI\Http\Controller\DataRequest\ReleaseDataRequestController;
use App\Tests\Research\Integration\Export\ExportFixtureTrait;
use App\Tests\Support\Security\CsrfTokens;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * Release, export and download on the request page (#1635, ADR 045). Releasing, accepting the conditions, starting and
 * downloading as such are in RequestDataExtractStoryTest, the export itself in DataRequestExportTest.
 */
#[ResetDatabase]
final class DataRequestReleaseControllerTest extends WebTestCase
{
    use CsrfTokens;
    use ExportFixtureTrait;

    private const string TOTAL = 'SELECT count(*) AS allocations, array_agg(DISTINCT a.hospital_id) AS _hospital_ids FROM allocation a';
    private const string BY_LOCATION = 'SELECT h.location, count(*) AS allocations, array_agg(DISTINCT a.hospital_id) AS _hospital_ids FROM allocation a JOIN hospital h ON h.id = a.hospital_id GROUP BY h.location';

    #[\Override]
    protected function tearDown(): void
    {
        new Filesystem()->remove(glob(self::getContainer()->getParameter('app.research.exports_dir').'/*') ?: []);
        parent::tearDown();
    }

    /**
     * Posts refused on an approved request without a release.
     *
     * @return iterable<string, array{bool, string, bool, int}>
     */
    public static function refusedPosts(): iterable
    {
        yield 'the applicant releases' => [false, '/releases', true, 403];
        yield 'an administrator with an invalid token' => [true, '/releases', false, 403];
        yield 'starting a release that does not exist' => [true, '/releases/1/start', true, 404];
    }

    #[DataProvider('refusedPosts')]
    public function testAReleasePostIsRefused(bool $asAdmin, string $path, bool $validToken, int $status): void
    {
        $client = self::createClient();
        $applicant = UserFactory::new()->asParticipant()->create();
        $admin = UserFactory::new()->asAdmin()->create();
        $request = $this->approvedWithQuery($applicant, $admin);
        $client->loginUser($asAdmin ? $admin : $applicant);
        $token = $validToken ? $this->csrfToken($client, ReleaseDataRequestController::CSRF_PREFIX.$request->getPublicIdString()) : 'wrong';

        $client->request(Request::METHOD_POST, $this->url($request).$path, ['_token' => $token]);

        self::assertResponseStatusCodeSame($status);
    }

    public function testTheReleaseFormLeavesOutAnUntickedQueryAndKeepsTheConditions(): void
    {
        $client = self::createClient();
        $admin = UserFactory::new()->asAdmin()->create();
        $request = $this->approvedWithQuery(UserFactory::new()->asParticipant()->create(), $admin);
        $client->loginUser($admin);
        $form = $client->request(Request::METHOD_GET, $this->url($request))->filter('[data-testid="data-request-release-submit"]')->form();
        $form['queries'][1]->untick();
        $form['conditions']->setValue('Only for the approved purpose.');

        $client->submit($form);

        self::assertResponseRedirects($this->url($request).'#release');
        $release = $this->reload($request)->findRelease(1);
        self::assertSame(['by_location'], $release?->getExcludedQueries());
        self::assertSame('Only for the approved purpose.', $release->getConditions());
    }

    public function testTheExportDoesNotStartWithoutAcceptingTheConditions(): void
    {
        $client = self::createClient();
        $applicant = UserFactory::new()->asParticipant()->create();
        $admin = UserFactory::new()->asAdmin()->create();
        $request = $this->approvedWithQuery($applicant, $admin);
        $this->releases()->release($admin, $request, false, null, 'Only for the approved purpose.');
        $client->loginUser($applicant);
        $start = $client->request(Request::METHOD_GET, $this->url($request))->filter('[data-testid="data-request-export-start"]')->form();
        $accept = $start['accept_conditions'];
        self::assertInstanceOf(ChoiceFormField::class, $accept);
        $accept->untick();

        $client->submit($start);

        self::assertResponseRedirects($this->url($request).'#release');
        self::assertNull($this->reload($request)->findRelease(1)?->getRun());
    }

    /**
     * @return iterable<string, array{\Closure(): User, int}>
     */
    public static function refusedDownloads(): iterable
    {
        yield 'the Board sees the release but does not download' => [static fn (): User => UserFactory::new()->asBoardMember()->create(), 403];
        yield 'other participants do not see the release' => [static fn (): User => UserFactory::new()->asParticipant()->create(), 404];
    }

    /** Downloading is also part of RequestDataExtractStoryTest; here it proves the response headers. */
    public function testTheRecipientDownloadsTheArchive(): void
    {
        $client = self::createClient();
        [$request, $applicant] = $this->exportedFor();
        $client->loginUser($applicant);

        $client->request(Request::METHOD_GET, $this->url($request).'/releases/1/download');

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/gzip');
        self::assertStringContainsString('data-request-'.$request->getId().'-release-1.tar.gz', (string) $client->getResponse()->headers->get('Content-Disposition'));
    }

    /**
     * @param \Closure(): User $reader
     */
    #[DataProvider('refusedDownloads')]
    public function testTheDownloadIsRefused(\Closure $reader, int $status): void
    {
        $client = self::createClient();
        $request = $this->exported();
        $client->loginUser($reader());

        $client->request(Request::METHOD_GET, $this->url($request).'/releases/1/download');

        self::assertResponseStatusCodeSame($status);
    }

    public function testTheApplicantDoesNotTryTheRunAgain(): void
    {
        $client = self::createClient();
        [$request, $applicant] = $this->exportedFor();
        $client->loginUser($applicant);

        $client->request(Request::METHOD_POST, $this->url($request).'/releases/1/retry', [
            '_token' => $this->csrfToken($client, ReleaseDataRequestController::CSRF_PREFIX.$request->getPublicIdString()),
        ]);

        self::assertResponseStatusCodeSame(403);
    }

    public function testAdministratorsSeeTheConnectionAndTheRecordOfTheExport(): void
    {
        $client = self::createClient();
        $request = $this->exported();
        $client->loginUser(UserFactory::new()->asAdmin()->create());

        $client->request(Request::METHOD_GET, $this->url($request));

        self::assertSelectorExists('[data-testid="data-request-export-connection"][data-state="writable"]', 'the test connection uses the application user');
        self::assertSelectorTextContains('[data-testid="data-request-export-file"][data-file="total.csv"]', 'total.csv 1 5 5');
        self::assertSelectorExists('[data-testid="data-request-export-downloads"]');
    }

    public function testAnAdministratorRevokesAReleaseThroughTheForm(): void
    {
        $client = self::createClient();
        $admin = UserFactory::new()->asAdmin()->create();
        $request = $this->approvedWithQuery(UserFactory::new()->asParticipant()->create(), $admin);
        $this->releases()->release($admin, $request, false);
        $client->loginUser($admin);
        $form = $client->request(Request::METHOD_GET, $this->url($request))->filter('[data-testid="data-request-release-revoke"]')->form();
        $form['reason']->setValue('Released too early.');

        $client->submit($form);

        self::assertResponseRedirects($this->url($request).'#release');
        $release = $this->reload($request)->findRelease(1);
        self::assertSame(ReleaseStatus::Revoked, $release?->getStatus());
        self::assertSame('Released too early.', $release->getRevocationReason());
    }

    /**
     * Release 1 of the query "total", exported on the seeded hospitals and downloaded once by the applicant.
     */
    private function exported(): DataRequest
    {
        return $this->exportedFor()[0];
    }

    /**
     * @return array{DataRequest, User}
     */
    private function exportedFor(): array
    {
        $this->seedHospitals();
        $applicant = UserFactory::new()->asParticipant()->create();
        $admin = UserFactory::new()->asAdmin()->create();
        $request = $this->approvedWithQuery($applicant, $admin);
        $release = $this->releases()->release($admin, $request, false, ['total']);
        $this->releases()->start($applicant, $release);
        $run = $release->getRun();
        self::assertInstanceOf(DataRequestExportRun::class, $run);
        $this->releases()->download($applicant, $run);

        return [$request, $applicant];
    }

    private function reload(DataRequest $request): DataRequest
    {
        self::getContainer()->get('doctrine')->getManager()->clear();
        $reloaded = self::getContainer()->get(DataRequestRepository::class)->findOneByPublicId($request->getPublicIdString());
        self::assertInstanceOf(DataRequest::class, $reloaded);

        return $reloaded;
    }

    private function releases(): DataRequestReleaseService
    {
        return self::getContainer()->get(DataRequestReleaseService::class);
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
        $queries = self::getContainer()->get(DataRequestQueryService::class);
        $queries->add($admin, $request, 'total', 'All allocations.', QueryKind::Aggregated, self::TOTAL);
        $queries->add($admin, $request, 'by_location', 'Allocations per location.', QueryKind::Aggregated, self::BY_LOCATION);

        return $request;
    }

    private function url(DataRequest $request): string
    {
        return '/requests/data/'.$request->getPublicIdString();
    }
}
