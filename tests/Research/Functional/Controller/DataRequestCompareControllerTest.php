<?php

declare(strict_types=1);

namespace App\Tests\Research\Functional\Controller;

use App\Research\Application\DataRequest\DataRequestDraft;
use App\Research\Application\DataRequest\DataRequestReviewService;
use App\Research\Application\DataRequest\DataRequestService;
use App\Research\Domain\Entity\DataRequest;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Comparing versions of a data extract request on its own page and the versions tab (#1635, ADR 045). Which pair a
 * reader compares and which fields they see is in VersionComparisonTest.
 */
#[ResetDatabase]
final class DataRequestCompareControllerTest extends WebTestCase
{
    use Factories;

    public function testParticipantsCompareOnlyTheFieldsTheyCanSee(): void
    {
        $client = self::createClient();
        $request = $this->revisedRequest(UserFactory::new()->asParticipant()->create());
        $client->loginUser(UserFactory::new()->asParticipant()->create());

        $crawler = $client->request(Request::METHOD_GET, $this->url($request).'/compare');

        self::assertResponseIsSuccessful();
        self::assertSame(['variables'], $this->fields($crawler), 'the changed recipients stay hidden');
        self::assertCount(1, $crawler->filter('[data-field="variables"] [data-line="added"]'));
    }

    public function testOthersDoNotCompareTheVersionsOfSomeoneElsesDraft(): void
    {
        $client = self::createClient();
        $applicant = UserFactory::new()->asParticipant()->create();
        $request = self::getContainer()->get(DataRequestService::class)->createDraft($applicant, $this->draft('Month', 'Team A'));
        $client->loginUser(UserFactory::new()->asParticipant()->create());

        $client->request(Request::METHOD_GET, $this->url($request).'/compare');

        self::assertResponseStatusCodeSame(404);
    }

    public function testTheTimelineAndTheBasicsLinkToTheVersionsTab(): void
    {
        $client = self::createClient();
        $applicant = UserFactory::new()->asParticipant()->create();
        $request = $this->revisedRequest($applicant);

        $client->loginUser($applicant);
        $crawler = $client->request(Request::METHOD_GET, $this->url($request));

        self::assertSame('#tab-versions', $crawler->filter('[data-testid="data-request-compare-link"]')->attr('href'));
        self::assertStringEndsWith('?from=1&to=2#tab-versions', (string) $crawler->filter('[data-testid="data-request-event-compare"]')->attr('href'));
        self::assertSame(['variables', 'recipients'], $crawler->filter('[data-testid="data-request-versions"] [data-testid="data-request-change"]')->each(static fn (Crawler $card): string => (string) $card->attr('data-field')), 'the versions tab compares the latest with the one before');
        self::assertSame('2', $crawler->filter('[data-tab="tab-versions"] [data-testid="data-request-tab-count"]')->text());
    }

    /**
     * A request returned by the formal check, with a second, submitted version that changes variables and recipients.
     */
    private function revisedRequest(User $applicant): DataRequest
    {
        $service = self::getContainer()->get(DataRequestService::class);
        $request = $service->createDraft($applicant, $this->draft("Month\nPZC", 'Team A'));
        $service->submit($applicant, $request);
        self::getContainer()->get(DataRequestReviewService::class)->returnRequest(UserFactory::new()->asAdmin()->create(), $request, 'Please name the age groups.');
        $service->updateDraft($applicant, $request, $this->draft("Month\nPZC\nAge group", 'Team B'));
        $service->submit($applicant, $request);

        return $request;
    }

    private function draft(string $variables, string $recipients): DataRequestDraft
    {
        $draft = new DataRequestDraft();
        $draft->title = 'Stroke pathways';
        $draft->summary = 'Summary';
        $draft->institution = 'University';
        $draft->purpose = 'Purpose';
        $draft->periodFrom = new \DateTimeImmutable('2024-01-01');
        $draft->periodTo = new \DateTimeImmutable('2024-12-31');
        $draft->population = 'All allocations';
        $draft->variables = $variables;
        $draft->granularity = 'Month';
        $draft->recipients = $recipients;
        $draft->description = 'Description';
        $draft->dataNeeds = 'Data needs';
        $draft->responsiblePersons = 'Dr. A';
        $draft->conflictsOfInterest = 'none';
        $draft->ethics = 'Not needed';

        return $draft;
    }

    /**
     * @return list<string>
     */
    private function fields(Crawler $crawler): array
    {
        return $crawler->filter('[data-testid="data-request-change"]')->each(static fn (Crawler $card): string => (string) $card->attr('data-field'));
    }

    private function url(DataRequest $request): string
    {
        return '/requests/data/'.$request->getPublicIdString();
    }
}
