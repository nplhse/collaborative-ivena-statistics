<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Functional\Controller;

use App\Encounter\Domain\Enum\EncounterGrantAction;
use App\Tests\Support\Encounter\EncounterTestFixtures;
use App\User\Domain\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Landing page of the data preparation tool (#1130): versions, changelog, grant-dependent key link and the local map
 * template downloads. The local map page belongs to the contribution that defines the local map (#2737): the ED visit
 * plugin tests it and the guide's link to it (EdVisitDataPrepLocalMapPageTest); without a local map page the guide
 * links none (EdVisitBundleDisabledTest).
 *
 * Moved/covered:
 * - the notes of the changelog entries 1.5.0, 1.4.0, 1.3.0 and 1.2.0 → DataPrepChangelogTest::testEveryEntryHasNotes and
 *   ::testNotesAreTranslatedInEnglishAndGerman (the page shows the entries in the order checked here).
 */
#[ResetDatabase]
final class DataPrepGuideControllerTest extends WebTestCase
{
    use EncounterTestFixtures;
    use Factories;

    /**
     * @return iterable<string, array{string}>
     */
    public static function guidePages(): iterable
    {
        yield 'guide' => ['/tools/data-prep'];
        yield 'key page' => ['/tools/data-prep/key'];
        yield 'local map template' => ['/tools/data-prep/local-map-template.json'];
    }

    public function testGuestIsSentToTheLogin(): void
    {
        $client = self::createClient();

        $client->request(Request::METHOD_GET, '/tools/data-prep');

        self::assertResponseRedirects();
    }

    #[DataProvider('guidePages')]
    public function testPagesNeedTheBetaRole(string $url): void
    {
        $client = self::createClient();
        $client->loginUser($this->user(['ROLE_USER', 'ROLE_PARTICIPANT']));

        $client->request(Request::METHOD_GET, $url);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testPageShowsTheVersionsTheDownloadAndTheChangelogNewestFirst(): void
    {
        $client = self::createClient();
        $client->loginUser($this->user());

        $crawler = $client->request(Request::METHOD_GET, '/tools/data-prep');

        self::assertResponseIsSuccessful();
        self::assertSame('Encounter data preparation', trim($crawler->filter('.breadcrumb-item.active')->text()));
        self::assertSame('1.7.0', trim($crawler->filter('[data-test="data-prep-version"]')->text()));
        self::assertSame('2026-12-17', trim($crawler->filter('[data-test="data-prep-released-at"]')->text()));
        self::assertSame('1.0.0', trim($crawler->filter('[data-test="data-prep-min-version"]')->text()));
        $download = $crawler->filter('[data-test="data-prep-download"]');
        self::assertSame('/tools/data-prep/download', $download->attr('href'));
        self::assertSame('encounter-data-prep-1.7.0.html', $download->attr('download'));
        self::assertSame(['1.7.0', '1.6.0', '1.5.0', '1.4.0', '1.3.0', '1.2.0', '1.1.0', '1.0.2', '1.0.1', '1.0.0'], $crawler->filter('[data-test="data-prep-changelog-entry"]')->each(static fn ($entry): ?string => $entry->attr('data-version')));
        self::assertContains('Besuche (Test-PoC)', $crawler->filter('[data-test="data-prep-profile"]')->each(static fn ($item): string => trim(explode(':', $item->text())[0])), 'the profiles of the contributions are listed');
        self::assertSelectorExists('[data-test="data-prep-no-hospitals"]');
        self::assertSame('/tools/data-prep/key', $crawler->filter('[data-test="data-prep-key-link"]')->attr('href'));
        self::assertSelectorExists('[data-test="data-prep-step-map"]', 'the tool always has the mappings step');
        self::assertSelectorNotExists('[data-test="data-prep-key-change"]', 'the key change link is on the key page');
        self::assertContains('/explore/inpatient-stays', $crawler->filter('[data-test="data-prep-review"]')->each(static fn ($link): ?string => $link->attr('href')), 'the review page of a contribution is linked (#2464)');
    }

    public function testOwnerWithoutGrantSeesTheHospitalWithTheGrantManagementButNoUpload(): void
    {
        $client = self::createClient();
        $owner = $this->user();
        $hospital = $this->hospital($owner);
        $client->loginUser($owner);

        $crawler = $client->request(Request::METHOD_GET, '/tools/data-prep');

        self::assertResponseIsSuccessful();
        $row = $crawler->filter(sprintf('[data-test="data-prep-hospital"][data-hospital="%d"]', $hospital->getId()));
        self::assertCount(1, $row, 'an owner without a grant still sees the hospital');
        self::assertCount(0, $row->filter('[data-test="data-prep-grant-action"]'));
        self::assertCount(1, $row->filter('[data-test="data-prep-manage-grants"]'));
        // The owner has no encounter upload grant, so the guide offers no upload (#1351).
        self::assertSelectorNotExists('[data-test="data-prep-guide-upload"]');
    }

    public function testOwnerGetsTheKeyChangeLinkOnTheKeyPage(): void
    {
        $client = self::createClient();
        $owner = $this->user();
        $hospital = $this->hospital($owner);
        $client->loginUser($owner);

        $crawler = $client->request(Request::METHOD_GET, '/tools/data-prep/key');

        self::assertResponseIsSuccessful();
        self::assertSame('Key file and key generations', trim($crawler->filter('.breadcrumb-item.active')->text()));
        self::assertSame(sprintf('/hospitals/%d/edit/encounter-key', $hospital->getId()), $crawler->filter('[data-test="data-prep-key-change"]')->attr('href'));
        self::assertSelectorNotExists('[data-test="data-prep-key-who"]');
    }

    public function testUploaderSeesTheGrantAndTheUploadLink(): void
    {
        $client = self::createClient();
        [$hospitalId, $uploader] = $this->hospitalWithUploader();
        $client->loginUser($uploader);

        $crawler = $client->request(Request::METHOD_GET, '/tools/data-prep');

        self::assertResponseIsSuccessful();
        $row = $crawler->filter(sprintf('[data-test="data-prep-hospital"][data-hospital="%d"]', $hospitalId));
        self::assertSame(['Upload'], $row->filter('[data-test="data-prep-grant-action"]')->each(static fn ($badge): string => trim($badge->text())));
        self::assertCount(0, $row->filter('[data-test="data-prep-manage-grants"]'));
        self::assertSelectorExists('[data-test="data-prep-guide-upload"][href="/import/new"]');
    }

    public function testUploaderSeesWhoCanChangeTheKey(): void
    {
        $client = self::createClient();
        [, $uploader] = $this->hospitalWithUploader();
        $client->loginUser($uploader);

        $client->request(Request::METHOD_GET, '/tools/data-prep/key');

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-test="data-prep-key-change"]');
        self::assertSelectorExists('[data-test="data-prep-key-who"]');
    }

    public function testAdministratorSeesTheAdminNote(): void
    {
        $client = self::createClient();
        $client->loginUser($this->admin());
        $client->request(Request::METHOD_GET, '/tools/data-prep/key');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-test="data-prep-key-admin"]');
        self::assertSelectorNotExists('[data-test="data-prep-key-who"]');
    }

    public function testAnUnknownLocalMapFileIsNotFound(): void
    {
        $client = self::createClient();
        $client->loginUser($this->user());

        $client->request(Request::METHOD_GET, '/tools/data-prep/local-map-other.json');

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    /**
     * @return array{int, User} the hospital id and a member with the upload grant
     */
    private function hospitalWithUploader(): array
    {
        $hospital = $this->hospital($this->user());
        $uploader = $this->user();
        $this->hospitalGrant($hospital, $uploader);
        $this->encounterGrant($hospital, $uploader, [EncounterGrantAction::Upload]);

        return [(int) $hospital->getId(), $uploader];
    }
}
