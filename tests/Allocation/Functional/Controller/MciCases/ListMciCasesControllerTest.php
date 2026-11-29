<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Functional\Controller\MciCases;

use App\Allocation\Domain\Entity\MciCase;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\MciCaseFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Tests\Support\Security\InteractsWithAuthenticatedUser;
use App\User\Domain\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

#[ResetDatabase]
final class ListMciCasesControllerTest extends WebTestCase
{
    use Factories;
    use InteractsWithAuthenticatedUser;

    private const string SHARED_MCI_ID = 'evt-shared-42';

    private const string OTHER_MCI_ID = 'evt-other-99';

    public function testListShowsEveryMciCaseWithoutAFilter(): void
    {
        $client = $this->createClientAsParticipant();
        $this->createSharedAndOtherCases();

        $client->request(Request::METHOD_GET, '/explore/mci_case');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('table.table thead', 'MCI title');
        self::assertSelectorTextContains('table', 'Hospital Alpha');
        self::assertSelectorTextContains('table', 'Hospital Beta');
        self::assertSelectorTextContains('table', 'Hospital Gamma');
        self::assertSelectorNotExists('[data-testid="mci-case-filters-active"]');
        self::assertSelectorTextContains('[data-testid="mci-case-filters-drawer-trigger"]', 'Filters');
        self::assertSelectorExists('a[href="/explore/mci_case?mciId='.rawurlencode(self::SHARED_MCI_ID).'"]');
        self::assertSelectorExists('a[href="/explore/mci_case?mciId='.rawurlencode(self::OTHER_MCI_ID).'"]');
    }

    public function testCardsUseTheCaseTitleAndADetailLink(): void
    {
        $client = $this->createClientAsParticipant();
        $this->createSharedAndOtherCases();

        $crawler = $client->request(Request::METHOD_GET, '/explore/mci_case');

        self::assertResponseIsSuccessful();
        $row = $crawler->filter('table.table tbody tr')->first();
        self::assertCount(1, $row->filter('td.data-table-cell--primary'));
        self::assertNotSame('', trim($row->filter('td.data-table-cell--primary')->text()));
        $actions = $row->filter('td.data-table-cell--action-link');
        self::assertSame(
            $actions->filter('.btn-actions a')->attr('href'),
            $actions->filter('a[data-testid="data-table-row-link"]')->attr('href'),
        );
    }

    /**
     * Which cases a filter keeps is tested in MciCaseListFilterTest; the page shows each active filter as a badge
     * with a readable label and keeps it as a hidden field of the drawer.
     */
    public function testActiveFiltersAreShownAsBadgesAndKeptInTheDrawer(): void
    {
        $client = $this->createClientAsParticipant();
        $alpha = $this->createMciCase(self::SHARED_MCI_ID, 'Bridge collapse west', 'Hospital Alpha', 'Night import', new \DateTimeImmutable('2024-01-15 08:00:00'));
        $this->createMciCase(self::OTHER_MCI_ID, 'Unrelated incident', 'Hospital Gamma', 'Other import');
        $import = $alpha->getImport();
        $hospital = $alpha->getHospital();
        self::assertNotNull($import);
        self::assertNotNull($hospital);

        $client->request(Request::METHOD_GET, sprintf(
            '/explore/mci_case?mciId=%s&importId=%d&hospital=%d&transportType=G&arrivalFrom=2024-01-01&arrivalUntil=2024-01-31&search=collapse',
            rawurlencode(self::SHARED_MCI_ID),
            $import->getId(),
            $hospital->getId(),
        ));

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('table', 'Hospital Alpha');
        self::assertSelectorTextNotContains('table', 'Hospital Gamma');
        $badges = '[data-testid="mci-case-filters-active"]';
        self::assertSelectorTextContains($badges, 'Active filters');
        self::assertSelectorTextContains($badges, 'MCI ID');
        self::assertSelectorTextContains($badges, self::SHARED_MCI_ID);
        self::assertSelectorTextContains($badges, 'Night import');
        self::assertSelectorTextContains($badges, 'Hospital Alpha');
        self::assertSelectorTextContains($badges, 'Transport type: Ground');
        self::assertSelectorTextContains($badges, '01.01.2024');
        self::assertSelectorTextContains($badges, '31.01.2024');
        self::assertSelectorTextContains($badges, 'Search');
        self::assertSelectorTextNotContains($badges, 'stats.analysis_explorer');
        self::assertSelectorExists('[data-testid="mci-case-filters-clear"]');
        self::assertSelectorExists('#mci-case-filters input[type="hidden"][name="mciId"][value="'.self::SHARED_MCI_ID.'"]');
        self::assertSelectorExists('#mci-case-filters input[type="hidden"][name="importId"][value="'.$import->getId().'"]');
        self::assertSelectorNotExists('select[name="importId"]');
        self::assertSelectorExists('select[name="hospital"]');
        self::assertSelectorExists('input[name="search"]');
    }

    public function testEmptySearchOffersResetWithoutASeparateSearchAlert(): void
    {
        $client = $this->createClientAsParticipant();
        $this->createSharedAndOtherCases();

        $client->request(Request::METHOD_GET, '/explore/mci_case?search=nothing-matches-this');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-testid="mci-case-filters-active"]', 'nothing-matches-this');
        self::assertSelectorTextContains('.empty-title', 'No results for the current filters');
        self::assertSelectorExists('.empty-action a[href="/explore/mci_case"]:not([target])');
        self::assertStringNotContainsString('Searching for:', (string) $client->getResponse()->getContent());
    }

    private function createSharedAndOtherCases(): void
    {
        $this->createMciCase(self::SHARED_MCI_ID, 'Bridge collapse west', 'Hospital Alpha');
        $this->createMciCase(self::SHARED_MCI_ID, 'Bridge collapse east', 'Hospital Beta');
        $this->createMciCase(self::OTHER_MCI_ID, 'Unrelated incident', 'Hospital Gamma');
    }

    private function createMciCase(
        string $mciId,
        string $title,
        string $hospitalName,
        ?string $importName = null,
        ?\DateTimeImmutable $arrivalAt = null,
    ): MciCase {
        $user = UserFactory::createOne();
        $state = StateFactory::createOne();
        $dispatchArea = DispatchAreaFactory::createOne(['state' => $state]);
        $hospital = HospitalFactory::createOne([
            'name' => $hospitalName,
            'owner' => $user,
            'createdBy' => $user,
            'state' => $state,
            'dispatchArea' => $dispatchArea,
        ]);
        $importAttributes = [
            'hospital' => $hospital,
            'createdBy' => $user,
        ];
        if (null !== $importName) {
            $importAttributes['name'] = $importName;
        }
        $import = ImportFactory::createOne($importAttributes);

        $attributes = [
            'mciId' => $mciId,
            'mciTitle' => $title,
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'import' => $import,
            'hospital' => $hospital,
            'occasion' => null,
            'speciality' => null,
            'department' => null,
            'infection' => null,
            'indicationRaw' => null,
            'indicationNormalized' => null,
        ];
        if ($arrivalAt instanceof \DateTimeImmutable) {
            $attributes['arrivalAt'] = $arrivalAt;
        }

        return MciCaseFactory::createOne($attributes);
    }
}
