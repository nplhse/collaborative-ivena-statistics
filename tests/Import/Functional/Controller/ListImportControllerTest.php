<?php

declare(strict_types=1);

namespace App\Tests\Import\Functional\Controller;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Import\UI\Http\DTO\ListImportQueryParametersDTO;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Page wiring of the import list. Visibility, filters and sorting are covered by
 * {@see \App\Tests\Import\Integration\Query\ListImportsQueryTest}.
 */
#[ResetDatabase]
final class ListImportControllerTest extends WebTestCase
{
    use ClockSensitiveTrait;
    use Factories;

    public function testEmptyListOffersImportWhenTheUserCanImport(): void
    {
        $client = self::createClient();
        [$owner] = $this->seedBaseActors();

        $crawler = $this->requestAsUser($client, $owner, '/import');

        self::assertSame('No imports yet', trim($crawler->filter('.empty-title')->text('')));
        self::assertStringContainsString('Import your first IVENA dataset', $crawler->filter('.empty-subtitle')->text(''));
        $importLink = $crawler->filter('.empty-action a[href="/import/new"]');
        self::assertGreaterThan(0, $importLink->count());
        self::assertSame('_top', $importLink->attr('target'));
    }

    public function testEmptyListDoesNotOfferImportWithoutPermission(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne([
            'username' => 'no-import-user',
            'roles' => ['ROLE_USER', 'ROLE_PARTICIPANT'],
        ]);

        $crawler = $this->requestAsUser($client, $user, '/import');

        self::assertStringContainsString('requires permission', $crawler->filter('.empty-subtitle')->text(''));
        self::assertCount(0, $crawler->filter('a[href="/import/new"]'));
        $onboarding = $crawler->filter('.empty-action a[href="/"]');
        self::assertGreaterThan(0, $onboarding->count());
        self::assertSame('_top', $onboarding->attr('target'));
    }

    public function testFilteredEmptyListOffersResetInsteadOfImport(): void
    {
        $client = self::createClient();
        [$owner] = $this->seedBaseActors();

        $crawler = $this->requestAsUser($client, $owner, '/import?search=nothing-matches-this');

        self::assertSame('No results for the current filters', trim($crawler->filter('.empty-title')->text('')));
        self::assertStringContainsString('nothing-matches-this', $crawler->filter('.alert-info')->text());
        self::assertStringNotContainsString('Searching for:', $crawler->text());
        $reset = $crawler->filter('.empty-action a');
        self::assertGreaterThan(0, $reset->count());
        self::assertNull($reset->attr('target'));
        self::assertStringContainsString('Reset filters', $crawler->filter('.empty-action')->text(''));
        self::assertCount(0, $crawler->filter('.empty-action a[href="/import/new"]'));
    }

    public function testTableWithResultsIsShown(): void
    {
        $client = self::createClient();
        [$owner] = $this->seedImportsWithFactory(10);

        $crawler = $this->requestAsUser($client, $owner, '/import');

        self::assertCount(1, $crawler->filter('table.table thead'));
        $rows = $crawler->filter('table.table tbody tr');
        self::assertCount(10, $rows);
        self::assertGreaterThanOrEqual(6, $rows->eq(0)->filter('td')->count());
        self::assertNotSame('', trim($rows->eq(0)->filter('td')->eq(1)->text('')));
        $resultCount = (string) preg_replace('/\s+/', ' ', $crawler->filter('#result-count')->text(''));
        self::assertStringContainsString('1', $resultCount);
        self::assertStringContainsString('10', $resultCount);
    }

    public function testTableCanBePaginated(): void
    {
        $client = self::createClient();
        [$owner] = $this->seedImportsWithFactory(35);

        $crawler = $this->requestAsUser($client, $owner, '/import?page=2');

        self::assertCount(10, $crawler->filter('table.table tbody tr'));
        $resultCount = (string) preg_replace('/\s+/', ' ', $crawler->filter('#result-count')->text(''));
        self::assertStringContainsString('26', $resultCount);
        self::assertStringContainsString('35', $resultCount);
    }

    public function testEmptyFilterQueryParamsAreAccepted(): void
    {
        $client = self::createClient();
        [$owner, $hospital, $createdBy] = $this->seedBaseActors();
        $this->createImportForList('Filtered Import', $hospital, $createdBy);

        $crawler = $this->requestAsUser($client, $owner, \sprintf(
            '/import?hospitalId=%d&ownerId=&status=&createdFrom=&createdUntil=',
            $hospital->getId(),
        ));

        self::assertStringContainsString('Filtered Import', $crawler->text());
        self::assertGreaterThan(0, $crawler->filter('.alert-info .badge')->count());
    }

    public function testDefaultDateFiltersAreApplied(): void
    {
        self::mockTime('2026-03-15 10:00:00');
        $client = self::createClient();
        [$owner] = $this->seedImportsWithFactory(1);

        $crawler = $this->requestAsUser($client, $owner, '/import');

        self::assertSame(ListImportQueryParametersDTO::DEFAULT_CREATED_FROM, $crawler->filter('#import-filter-created-from')->attr('value'));
        self::assertSame('2026-03-15', $crawler->filter('#import-filter-created-until')->attr('value'));
    }

    public function testFilterDrawerRendersTriggerAndFooter(): void
    {
        $client = self::createClient();
        [$owner] = $this->seedImportsWithFactory(1);

        $this->requestAsUser($client, $owner, '/import?search=klinik&sortBy=name&orderBy=desc&page=2');

        self::assertSelectorExists('[data-testid="import-filters-drawer-trigger"]');
        self::assertSelectorExists('[data-testid="import-filters-drawer"]');
        self::assertSelectorExists('#import-filters .offcanvas-footer');
        self::assertSelectorExists('[data-testid="import-filters-cancel"]');
        self::assertSelectorExists('[data-testid="import-filters-apply"]');
        self::assertSelectorExists('[data-testid="import-filters-reset"]');
        self::assertSelectorExists('#import-filter-form input[type="hidden"][name="search"][value="klinik"]');
        self::assertSelectorExists('#import-filter-form input[type="hidden"][name="sortBy"][value="name"]');
        self::assertSelectorExists('#import-filter-form input[type="hidden"][name="orderBy"][value="desc"]');
        self::assertSelectorNotExists('#import-filter-form input[type="hidden"][name="page"]');
    }

    public function testActiveFilterBadgesShowHospitalAndOwnerNames(): void
    {
        $client = self::createClient();
        [, , $createdBy] = $this->seedBaseActors();
        $named = UserFactory::createOne([
            'username' => 'named-owner',
            'displayName' => 'Nora Named',
            'roles' => ['ROLE_USER', 'ROLE_PARTICIPANT'],
        ]);
        $namedHospital = HospitalFactory::createOne([
            'name' => 'Named Hospital',
            'owner' => $named,
            'createdBy' => $createdBy,
            'state' => StateFactory::createOne(),
            'dispatchArea' => DispatchAreaFactory::createOne(),
        ]);
        $this->createImportForList('Named Import', $namedHospital, $createdBy);
        $admin = UserFactory::createOne(['roles' => ['ROLE_ADMIN'], 'username' => 'list-admin']);

        $crawler = $this->requestAsUser($client, $admin, \sprintf('/import?hospitalId=%d&ownerId=%d', $namedHospital->getId(), $named->getId()));

        $filterAlert = $crawler->filter('.alert.alert-info')->text();
        self::assertStringContainsString('Active filters', $filterAlert);
        self::assertStringContainsString('Named Hospital', $filterAlert);
        self::assertStringContainsString('Nora Named (@named-owner)', $filterAlert);
        self::assertSame('Nora Named (@named-owner)', trim($crawler->filter('#import-filter-owner option[value="'.$named->getId().'"]')->text()));
    }

    public function testRowAndFilterBadgesAreGermanForAGermanUser(): void
    {
        $client = self::createClient();
        [$owner, $hospital, $createdBy] = $this->seedBaseActors();
        $owner->setLocale('de');
        $this->createImportForList('Failed closure import', $hospital, $createdBy, [
            'type' => ImportType::CLOSURE,
            'status' => ImportStatus::FAILED,
            'createdAt' => new \DateTimeImmutable('2025-06-01 10:00:00'),
            'exportStartsAt' => new \DateTimeImmutable('2025-03-01 00:00:00'),
            'exportEndsAt' => new \DateTimeImmutable('2025-03-31 00:00:00'),
        ]);

        $crawler = $this->requestAsUser($client, $owner, \sprintf(
            '/import?status=Failed&type=Closure&ownerId=%d&createdFrom=2025-01-01&createdUntil=2025-12-31&periodFrom=2025-03-01&periodUntil=2025-03-31',
            $owner->getId(),
        ));

        $rowBadges = $crawler->filter('table tbody tr')->first()->filter('.status')->each(static fn (Crawler $badge): string => trim($badge->text()));
        self::assertSame(['Schließung', 'Fehlgeschlagen'], $rowBadges);
        $filterBadges = $crawler->filter('.badge.bg-blue-lt')->each(static fn (Crawler $badge): string => trim((string) preg_replace('/\s+/', ' ', $badge->text())));
        self::assertContains('Krankenhaus-Eigentümer: '.$owner->getUsername(), $filterBadges);
        self::assertContains('Erstellt ab: 01.01.2025', $filterBadges);
        self::assertContains('Erstellt bis: 31.12.2025', $filterBadges);
        self::assertContains('Typ: Schließung', $filterBadges);
        self::assertContains('Daten ab: 01.03.2025', $filterBadges);
        self::assertContains('Daten bis: 31.03.2025', $filterBadges);
        self::assertStringContainsString('Aktive Filter', $crawler->filter('.alert.alert-info')->text());
        self::assertStringContainsString('Fehlgeschlagen', $crawler->filter('.alert.alert-info')->text());
        self::assertStringNotContainsString('Failed', $crawler->filter('.alert.alert-info')->text());
        self::assertSame('Closure', $crawler->filter('#import-filter-type option[selected]')->attr('value'));
        self::assertStringNotContainsString('label.import.filter', $crawler->text());
    }

    /**
     * @param \Zenstruck\Foundry\Persistence\Proxy<User>|User $user
     */
    private function requestAsUser(KernelBrowser $client, object $user, string $uri): Crawler
    {
        $client->loginUser($user);
        $client->request(Request::METHOD_GET, $uri);
        self::assertResponseIsSuccessful();

        return $client->getCrawler();
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function createImportForList(string $name, Hospital $hospital, User $createdBy, array $overrides = []): void
    {
        ImportFactory::createOne([
            'name' => $name,
            'hospital' => $hospital,
            'type' => ImportType::ALLOCATION,
            'status' => ImportStatus::PENDING,
            'createdAt' => new \DateTimeImmutable('2026-03-10 10:00:00'),
            'filePath' => '/tmp/list-import.csv',
            'fileExtension' => 'csv',
            'fileMimeType' => 'text/csv',
            'fileSize' => 12,
            'rowCount' => 5,
            'rowsPassed' => 4,
            'rowsRejected' => 1,
            'runCount' => 0,
            'runTime' => 0,
            'createdBy' => $createdBy,
            ...$overrides,
        ]);
    }

    /**
     * @return array{0: User, 1: Hospital, 2: User}
     */
    private function seedBaseActors(): array
    {
        $owner = UserFactory::createOne([
            'username' => 'list-owner',
            'roles' => ['ROLE_USER', 'ROLE_PARTICIPANT'],
        ]);
        $createdBy = UserFactory::createOne(['username' => 'area-user']);
        $hospital = HospitalFactory::createOne([
            'name' => 'St. Test Hospital',
            'owner' => $owner,
            'createdBy' => $createdBy,
            'state' => StateFactory::createOne(['name' => 'Hessen']),
            'dispatchArea' => DispatchAreaFactory::createOne(['name' => 'Dispatch Area']),
        ]);

        return [$owner, $hospital, $createdBy];
    }

    /**
     * @return array{0: User}
     */
    private function seedImportsWithFactory(int $count): array
    {
        [$owner, $hospital, $createdBy] = $this->seedBaseActors();

        ImportFactory::createMany($count, static fn (int $i): array => [
            'name' => \sprintf('Import %02d', $i + 1),
            'hospital' => $hospital,
            'type' => ImportType::ALLOCATION,
            'status' => ImportStatus::PENDING,
            'createdAt' => new \DateTimeImmutable('2024-01-01 12:00:00'),
            'filePath' => \sprintf('/tmp/import_%02d.csv', $i + 1),
            'fileExtension' => 'csv',
            'fileMimeType' => 'text/csv',
            'fileSize' => 100,
            'fileChecksum' => \sprintf('checksum-%02d', $i + 1),
            'rowCount' => 5,
            'rowsPassed' => 4,
            'rowsRejected' => 1,
            'runCount' => 0,
            'runTime' => 0,
            'createdBy' => $createdBy,
        ]);

        return [$owner];
    }
}
