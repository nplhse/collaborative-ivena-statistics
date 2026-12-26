<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Functional\Controller\Indications;

use App\Allocation\Domain\Entity\IndicationRaw;
use App\Allocation\Domain\Enum\IndicationRawReviewStatus;
use App\Allocation\Infrastructure\Factory\AllocationFactory;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\IndicationNormalizedFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Tests\Support\Translation\AssertsNoMissingTranslations;
use App\User\Domain\Factory\UserFactory;
use App\User\Domain\Security\UserRole;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * The read-only details of a raw indication (#3241).
 */
#[ResetDatabase]
final class ShowIndicationRawControllerTest extends WebTestCase
{
    use AssertsNoMissingTranslations;

    public function testAParticipantReadsTheProposalWithoutAWayToDecide(): void
    {
        $client = $this->clientWithRoles(UserRole::USER, UserRole::PARTICIPANT);
        $target = IndicationNormalizedFactory::createOne(['code' => 331, 'name' => 'Chest pain']);
        $raw = IndicationRawFactory::createOne([
            'code' => 331,
            'name' => 'Pain, chest',
            'target' => $target,
            'reviewStatus' => IndicationRawReviewStatus::NeedsReview,
            'reviewComment' => 'Please compare with 332.',
            'firstMatchedBy' => UserFactory::createOne(['displayName' => 'Petra Proposer']),
            'firstMatchedAt' => new \DateTimeImmutable('2026-06-01 08:00:00'),
        ]);

        $crawler = $this->show($client, $raw);

        self::assertSame('Chest pain (331)', $crawler->filter('[data-testid="raw-indication-target"]')->text());
        self::assertSame('Please compare with 332.', $crawler->filter('[data-testid="raw-indication-comment"]')->text());
        self::assertStringContainsString('Petra Proposer', $crawler->filter('[data-testid="review-details"]')->text());
        self::assertSelectorNotExists('[data-testid="review-details-review"]');
        self::assertSelectorNotExists('#main-content form[method="post"]');
    }

    public function testAReviewerContinuesToTheReviewOfTheSameWorklist(): void
    {
        $client = $this->clientWithRoles(UserRole::USER, UserRole::PARTICIPANT, UserRole::REVIEW_INDICATIONS);
        $raw = IndicationRawFactory::createOne(['code' => 332, 'name' => '']);

        $crawler = $this->show($client, $raw, '?segment=unreviewed&search=332');

        self::assertSame('0', $crawler->filter('[data-testid="raw-indication-occurrences"]')->text());
        self::assertSelectorTextSame('h1', 'Without name');
        self::assertSame(
            '/tools/indication-review/'.$raw->getPublicIdString().'?segment=unreviewed&search=332',
            $crawler->filter('[data-testid="review-details-review"]')->attr('href'),
        );
    }

    public function testTheSamplesComeOnlyFromHospitalsTheUserMaySee(): void
    {
        $client = self::createClient();
        $owner = UserFactory::createOne(['roles' => [UserRole::USER, UserRole::PARTICIPANT], 'locale' => 'de']);
        $state = StateFactory::createOne();
        $area = DispatchAreaFactory::createOne(['state' => $state]);
        $own = HospitalFactory::createOne(['name' => 'Own Hospital', 'owner' => $owner, 'state' => $state, 'dispatchArea' => $area]);
        $foreign = HospitalFactory::createOne(['name' => 'Foreign Hospital', 'owner' => UserFactory::createOne(), 'state' => $state, 'dispatchArea' => $area]);
        SpecialityFactory::createOne();
        DepartmentFactory::createOne();
        AssignmentFactory::createOne();
        $raw = IndicationRawFactory::createOne(['code' => 333, 'name' => 'Brustschmerz']);
        foreach ([$own, $foreign] as $hospital) {
            AllocationFactory::createOne(['hospital' => $hospital, 'import' => ImportFactory::createOne(['hospital' => $hospital]), 'indicationRaw' => $raw]);
        }
        $client->loginUser($owner);
        $client->enableProfiler();

        $crawler = $this->show($client, $raw);

        $samples = $crawler->filter('[data-testid="sample-allocations"] tbody a');
        self::assertCount(1, $samples);
        self::assertStringContainsString('Own Hospital', $crawler->filter('[data-testid="sample-allocations"] tbody')->text());
        // The number over all hospitals is only for reviewers and administrators (#3292).
        self::assertSelectorNotExists('[data-testid="raw-indication-occurrences"]');
        $this->assertNoMissingTranslations($client->getProfile() ?: null);
    }

    public function testAPlainUserIsForbidden(): void
    {
        $client = $this->clientWithRoles(UserRole::USER);
        $raw = IndicationRawFactory::createOne();

        $client->request(Request::METHOD_GET, '/tools/indication-review/'.$raw->getPublicIdString().'/details');

        self::assertResponseStatusCodeSame(403);
    }

    private function clientWithRoles(string ...$roles): KernelBrowser
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne(['roles' => $roles]));

        return $client;
    }

    private function show(KernelBrowser $client, IndicationRaw $raw, string $query = ''): Crawler
    {
        $crawler = $client->request(Request::METHOD_GET, '/tools/indication-review/'.$raw->getPublicIdString().'/details'.$query);
        self::assertResponseIsSuccessful();

        return $crawler;
    }
}
