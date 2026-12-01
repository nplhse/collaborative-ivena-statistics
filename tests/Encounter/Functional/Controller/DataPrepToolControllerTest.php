<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Functional\Controller;

use App\Tests\Support\Encounter\EncounterTestFixtures;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * The update check, the download and the entry points of the offline data preparation tool (ADR 026).
 *
 * Moved/covered:
 * - the public MTS catalog of the ED visit plugin → MtsCatalogForDataPrepControllerTest (ED visit plugin);
 * - the content of the downloaded page (CSP, inlined scripts, key rules, department names, profile, field contract,
 *   MTS catalog, messages, no external resources) → DataPrepToolRendererTest (Integration/UI/DataPrep);
 * - the download link of the landing page → DataPrepGuideControllerTest::testPageShowsTheVersionsTheDownloadAndTheChangelogNewestFirst.
 */
#[ResetDatabase]
final class DataPrepToolControllerTest extends WebTestCase
{
    use EncounterTestFixtures;
    use Factories;

    public function testLatestVersionIsPublicWithoutCookies(): void
    {
        $client = self::createClient();
        $client->request(Request::METHOD_GET, '/data-prep/latest.json', server: ['HTTP_ORIGIN' => 'null']);

        self::assertResponseIsSuccessful();
        $response = $client->getResponse();
        self::assertSame('*', $response->headers->get('Access-Control-Allow-Origin'));
        self::assertSame([], $response->headers->getCookies(), 'The update check must not set cookies.');
        self::assertFalse($response->headers->has('Set-Cookie'));
        self::assertSame([
            'version' => '1.5.0',
            'minVersion' => '1.0.0',
            'releasedAt' => '2026-12-01',
            'downloadUrl' => 'http://localhost/tools/data-prep/download',
        ], json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR));
    }

    public function testGuestIsSentToTheLoginForTheDownload(): void
    {
        $client = self::createClient();

        $client->request(Request::METHOD_GET, '/tools/data-prep/download');

        self::assertResponseRedirects();
    }

    public function testDownloadNeedsTheBetaRole(): void
    {
        $client = self::createClient();
        $client->loginUser($this->user(['ROLE_USER', 'ROLE_PARTICIPANT']));

        $client->request(Request::METHOD_GET, '/tools/data-prep/download');

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testBetaUserDownloadsTheSelfContainedTool(): void
    {
        $client = self::createClient();
        $client->loginUser($this->user());

        $client->request(Request::METHOD_GET, '/tools/data-prep/download');

        self::assertResponseIsSuccessful();
        self::assertSame('attachment; filename=encounter-data-prep-1.5.0.html', $client->getResponse()->headers->get('Content-Disposition'));
        self::assertStringContainsString('globalThis.EncounterDataPrep', (string) $client->getResponse()->getContent());
    }

    public function testTheToolsCardLinksTheLandingPage(): void
    {
        $client = self::createClient();
        $client->loginUser($this->user());

        $crawler = $client->request(Request::METHOD_GET, '/tools');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-tools-category="data_preparation"] [data-tool-key="encounter_data_prep"] [data-testid="tools-card-link"][href="/tools/data-prep"]'), 'the Tools card links the landing page (#1128)');
    }

    public function testTheLandingPageMarksTheToolsNavigationEntry(): void
    {
        $client = self::createClient();
        $client->loginUser($this->user());

        $client->request(Request::METHOD_GET, '/tools/data-prep');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#navbar-menu li.nav-item.active[data-testid="nav-tools"]');
    }
}
