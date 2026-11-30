<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Functional\Controller\Hospitals;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Enum\HospitalPermission;
use App\Allocation\Domain\HospitalPermissionMask;
use App\Allocation\Infrastructure\Factory\AllocationFactory;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalAccessGrantFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Statistics\Application\Contract\AllocationStatsProjectionRebuildInterface;
use App\Tests\Support\Translation\AssertsNoMissingTranslations;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Hospital cards and summary of My Hospitals (#971) per permission tier.
 */
#[ResetDatabase]
final class MyHospitalsOverviewTest extends WebTestCase
{
    use AssertsNoMissingTranslations;
    use ClockSensitiveTrait;
    use Factories;

    private const string CARD = '[data-testid="my-hospitals-card"]';

    private KernelBrowser $client;

    private User $owner;

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        self::mockTime(new \DateTimeImmutable('2026-03-20 10:00:00'));
        $this->owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT'], 'locale' => 'en']);
        StateFactory::createOne();
        DispatchAreaFactory::createOne();
        SpecialityFactory::createOne();
        DepartmentFactory::createOne();
        AssignmentFactory::createOne();
        IndicationRawFactory::createOne();
    }

    public function testOwnerSeesEveryPartAndAction(): void
    {
        $hospital = $this->hospitalWithData('Data Hospital');

        $this->client->loginUser($this->owner);
        $this->client->request(Request::METHOD_GET, '/hospitals');

        self::assertResponseIsSuccessful();
        self::assertSelectorCount(4, '[data-testid="my-hospitals-summary"] > div');
        self::assertSelectorTextContains('[data-testid="my-hospitals-summary-allocations"]', '3');
        self::assertSelectorTextContains('[data-testid="my-hospitals-summary"]', 'from 1 hospital with data');
        // One completed and one failed import: two finished, half of them successful.
        self::assertSelectorTextContains('[data-testid="my-hospitals-summary-imports"]', '2');
        self::assertSelectorTextContains('[data-testid="my-hospitals-summary-success-rate"]', '50 % successful');
        // January and February 2026 are fully covered; the rest of the window lies before the first import.
        self::assertSelectorTextContains('[data-testid="my-hospitals-summary-coverage"]', '2 of 11');

        self::assertSelectorTextContains(self::CARD, 'Owner');
        self::assertSelectorTextContains('[data-testid="my-hospitals-card-allocations"]', '3');
        self::assertSelectorTextContains('[data-testid="my-hospitals-card-period"]', 'Jan 15, 2026');
        self::assertSelectorTextContains('[data-testid="my-hospitals-card-period"]', 'Feb 28, 2026');
        self::assertSelectorTextContains('[data-testid="my-hospitals-card-coverage"]', '2 of 11');
        self::assertSelectorTextContains('[data-testid="my-hospitals-card-imports"]', '1 of 2 successful');
        self::assertSelectorTextContains('[data-testid="my-hospitals-card-imports"]', '(50%)');
        self::assertSelectorTextContains('[data-testid="my-hospitals-card-last-upload"]', 'Mar 10, 2026');
        self::assertSelectorTextContains('[data-testid="my-hospitals-card-own-uploads"]', '1');
        self::assertSelectorTextContains('[data-testid="my-hospitals-card-statistics"]', 'View statistics');
        self::assertSelectorExists('a[data-testid="my-hospitals-card-statistics"][href^="/statistics/?scope=hospital"][href$="'.$hospital->getId().'"]');
        self::assertSelectorExists('a[data-testid="my-hospitals-card-imports-link"][href="/import?hospitalId='.$hospital->getId().'"]');
        self::assertSelectorExists('a[data-testid="my-hospitals-card-upload"]');
        // Administrative actions sit in the card menu, not among the quick actions.
        self::assertSelectorExists('[data-testid="my-hospitals-card-menu"] + .dropdown-menu a[href="/hospitals/'.$hospital->getId().'/edit"]');
        self::assertSelectorExists('[data-testid="my-hospitals-card-menu"] + .dropdown-menu a[href="/hospitals/'.$hospital->getId().'/edit/access"]');
        self::assertSelectorNotExists('.card-footer a[href^="/hospitals/"]');
    }

    /**
     * Which parts follow which permission is tested in MyHospitalsOverviewBuilderTest; here a view-only grant shows
     * the card without statistics, imports and administration.
     */
    public function testAViewOnlyGrantHolderSeesTheCardWithoutStatisticsImportsOrAdministration(): void
    {
        $hospital = $this->hospitalWithData('Shared Hospital');
        $grantee = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT'], 'locale' => 'en']);
        HospitalAccessGrantFactory::createOne([
            'hospital' => $hospital,
            'user' => $grantee,
            'permissions' => HospitalPermissionMask::fromPermissions([HospitalPermission::View]),
            'createdBy' => $this->owner,
        ]);

        $this->client->loginUser($grantee);
        $this->client->request(Request::METHOD_GET, '/hospitals');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains(self::CARD, 'Shared with you');
        self::assertSelectorTextContains('[data-testid="my-hospitals-card-allocations"]', '3');
        self::assertSelectorTextContains('[data-testid="my-hospitals-summary-allocations"]', '3');
        self::assertSelectorNotExists('[data-testid="my-hospitals-card-coverage"]');
        self::assertSelectorNotExists('[data-testid="my-hospitals-card-statistics"]');
        self::assertSelectorNotExists('[data-testid="my-hospitals-coverage"]');
        self::assertSelectorNotExists('[data-testid="my-hospitals-card-imports"]');
        self::assertSelectorNotExists('[data-testid="my-hospitals-card-upload"]');
        self::assertSelectorNotExists('[data-testid="my-hospitals-summary-imports"]');
        self::assertSelectorNotExists('[data-testid="my-hospitals-card-menu"]');
        self::assertSelectorNotExists('a[href="/hospitals/'.$hospital->getId().'/edit"]');
        self::assertSelectorNotExists('[data-testid="my-hospitals-card"] .card-footer');
    }

    public function testHeatmapDistinguishesGapsZeroAndPartialMonthsAcrossYears(): void
    {
        $hospital = HospitalFactory::createOne(['name' => 'Mixed Hospital', 'owner' => $this->owner, 'createdBy' => $this->owner]);
        // September 2025 with allocations, October not covered, November covered but without allocations,
        // December covered until the 15th.
        $this->coveredImport($hospital, '2025-09-01 00:00:00', '2025-09-30 23:59:00', ['2025-09-10 10:00:00']);
        $this->coveredImport($hospital, '2025-11-01 00:00:00', '2025-12-15 23:59:00', ['2025-12-05 10:00:00']);

        $this->client->loginUser($this->owner);
        $crawler = $this->client->request(Request::METHOD_GET, '/hospitals');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="my-hospitals-coverage-legend"]');
        self::assertSelectorNotExists('[data-testid="my-hospitals-card"] .import-coverage-cell');
        $block = $crawler->filter('[data-testid="my-hospitals-coverage-hospital"][data-hospital-id="'.$hospital->getId().'"]');
        self::assertSame(['2025', '2026'], $block->filter('[data-year]')->each(static fn ($row): string => (string) $row->attr('data-year')));
        self::assertSame(
            ['covered', 'missing', 'no_allocations', 'partial', 'outside', 'outside', 'in_progress'],
            $block->filter('[data-month]')->each(static fn ($cell): string => (string) $cell->attr('data-state')),
        );
        self::assertStringContainsString('is-gap', (string) $block->filter('[data-month="2025-10"]')->attr('class'));
        // Inside an import's period but without allocations, and after the last import: white "no data".
        self::assertStringContainsString('is-no-data', (string) $block->filter('[data-month="2025-11"]')->attr('class'));
        // The current month is white with a dashed frame.
        self::assertSame('import-coverage-cell is-no-data is-in-progress', $block->filter('[data-month="2026-03"]')->attr('class'));
        self::assertStringContainsString('is-no-data', (string) $block->filter('[data-month="2026-01"]')->attr('class'));
        self::assertStringContainsString(
            'No data delivered yet',
            (string) $block->filter('[data-month="2026-01"]')->attr('title'),
        );
        self::assertStringContainsString(
            '1 allocation, 15 of 31 days covered',
            (string) $block->filter('[data-month="2025-12"]')->attr('title'),
        );
    }

    public function testHospitalWithoutDataOffersTheUpload(): void
    {
        HospitalFactory::createOne(['name' => 'Empty Hospital', 'owner' => $this->owner, 'createdBy' => $this->owner]);

        $this->client->loginUser($this->owner);
        $this->client->request(Request::METHOD_GET, '/hospitals');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-testid="my-hospitals-card-no-data"]', 'No allocations have been imported');
        self::assertSelectorExists('a.btn-primary[data-testid="my-hospitals-card-upload"]');
        self::assertSelectorNotExists('[data-testid="my-hospitals-card-period"]');
        self::assertSelectorNotExists('[data-testid="my-hospitals-card-statistics"]');
        self::assertSelectorTextContains('[data-testid="my-hospitals-summary-period"]', 'No data yet');
    }

    public function testSelectionNarrowsCardsAndSummaryToOneHospital(): void
    {
        $alpha = $this->hospitalWithData('Alpha Hospital');
        $this->hospitalWithData('Beta Hospital');

        $this->client->loginUser($this->owner);
        $this->client->request(Request::METHOD_GET, '/hospitals', ['hospital' => $alpha->getPublicIdString()]);

        self::assertResponseIsSuccessful();
        self::assertSelectorCount(1, self::CARD);
        self::assertSelectorTextContains(self::CARD, 'Alpha Hospital');
        self::assertSelectorTextContains('[data-testid="my-hospitals-summary-allocations"]', '3');
        self::assertSelectorTextContains('[data-testid="my-hospitals-header-count"]', '1 of 2 hospitals');
        self::assertSelectorTextContains('[data-testid="my-hospitals-selection-toggle"]', 'Alpha Hospital');
        self::assertSelectorTextContains('[data-testid="my-hospitals-selection-option"].active', 'Alpha Hospital');
        self::assertSelectorNotExists('[data-testid="my-hospitals-selection-all"].active');
    }

    public function testCardShowsItsHintsCollapsedBehindTheirCount(): void
    {
        $hospital = $this->hospitalWithData('Alpha Hospital');
        $failed = $this->import($hospital, ImportStatus::FAILED, '2026-03-18 09:00:00');

        $this->client->loginUser($this->owner);
        $this->client->request(Request::METHOD_GET, '/hospitals');

        self::assertResponseIsSuccessful();
        $card = '[data-testid="my-hospitals-card-findings"]';
        self::assertSelectorTextContains($card.' [data-testid="my-hospitals-card-findings-toggle"]', '2 hints');
        self::assertSelectorCount(2, $card.' .collapse [data-testid="my-hospitals-finding"]');
        $hint = $this->client->getCrawler()->filter($card.' [data-testid="my-hospitals-finding"]')->first();
        self::assertSame('import_failed', $hint->attr('data-finding-type'));
        // The whole text, led by the import number, links to the import.
        $link = $hint->filter('[data-testid="my-hospitals-finding-link"]');
        self::assertSame(\sprintf('#%d: The import of Mar 18, 2026 failed.', (int) $failed->getId()), $link->text());
        self::assertSame(\sprintf('/import/%d', (int) $failed->getId()), $link->attr('href'));
    }

    public function testHintsStayInTheirCards(): void
    {
        $this->hospitalWithData('Alpha Hospital');
        $this->hospitalWithData('Beta Hospital');

        $this->client->loginUser($this->owner);
        $this->client->request(Request::METHOD_GET, '/hospitals');

        self::assertResponseIsSuccessful();
        self::assertSelectorCount(2, '[data-testid="my-hospitals-card-findings"]');
        self::assertSelectorCount(2, '[data-testid="my-hospitals-finding"]');
    }

    public function testGermanPageHasNoMissingTranslations(): void
    {
        $german = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT'], 'locale' => 'de']);
        $this->hospitalWithData('Daten-Klinik', $german);

        $this->client->enableProfiler();
        $this->client->loginUser($german);
        $this->client->request(Request::METHOD_GET, '/hospitals');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('title', 'Meine Krankenhäuser');
        self::assertSelectorTextContains('[data-testid="my-hospitals-summary-coverage"]', '2 von 11');
        self::assertSelectorTextContains('[data-testid="my-hospitals-summary-success-rate"]', '50 % erfolgreich');
        $profile = $this->client->getProfile();
        self::assertNotFalse($profile);
        $this->assertNoMissingTranslations($profile);
    }

    private function hospitalWithData(string $name, ?User $owner = null): Hospital
    {
        $owner ??= $this->owner;
        $hospital = HospitalFactory::createOne(['name' => $name, 'owner' => $owner, 'createdBy' => $owner]);

        // Covers 1 January to 28 February 2026; a later import failed.
        $import = $this->import($hospital, ImportStatus::COMPLETED, '2026-03-10 10:00:00', $owner);
        $import->setExportStartsAt(new \DateTimeImmutable('2026-01-01 00:00:00'));
        $import->setExportEndsAt(new \DateTimeImmutable('2026-02-28 23:59:00'));
        foreach (['2026-01-15 08:00:00', '2026-02-14 12:00:00', '2026-02-28 20:00:00'] as $createdAt) {
            AllocationFactory::createOne([
                'hospital' => $hospital,
                'import' => $import,
                'createdAt' => new \DateTimeImmutable($createdAt),
                'arrivalAt' => new \DateTimeImmutable($createdAt)->modify('+20 minutes'),
            ]);
        }
        $this->import($hospital, ImportStatus::FAILED, '2026-03-15 10:00:00', $owner);
        self::getContainer()->get('doctrine')->getManager()->flush();
        self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class)->rebuildForImport((int) $import->getId());

        return $hospital;
    }

    /**
     * @param list<string> $allocations
     */
    private function coveredImport(Hospital $hospital, string $startsAt, string $endsAt, array $allocations): void
    {
        $import = $this->import($hospital, ImportStatus::COMPLETED, '2026-01-05 10:00:00');
        $import->setExportStartsAt(new \DateTimeImmutable($startsAt));
        $import->setExportEndsAt(new \DateTimeImmutable($endsAt));
        foreach ($allocations as $createdAt) {
            AllocationFactory::createOne([
                'hospital' => $hospital,
                'import' => $import,
                'createdAt' => new \DateTimeImmutable($createdAt),
                'arrivalAt' => new \DateTimeImmutable($createdAt)->modify('+20 minutes'),
            ]);
        }
        self::getContainer()->get('doctrine')->getManager()->flush();
        self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class)->rebuildForImport((int) $import->getId());
    }

    private function import(Hospital $hospital, ImportStatus $status, string $createdAt, ?User $uploader = null): Import
    {
        return ImportFactory::createOne([
            'hospital' => $hospital,
            'createdBy' => $uploader ?? $this->owner,
            'status' => $status,
            'type' => ImportType::ALLOCATION,
            'createdAt' => new \DateTimeImmutable($createdAt),
        ]);
    }
}
