<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Tests\Functional\Controller;

use App\Allocation\Domain\Entity\Hospital;
use App\Encounter\Domain\Entity\Encounter;
use App\Encounter\Domain\Enum\EncounterGrantAction;
use App\Encounter\Domain\Enum\Gender;
use App\Statistics\Contract\FactSource\FactDimension;
use App\Tests\Support\Encounter\EncounterDataFixtures;
use App\Tests\Support\Encounter\EncounterTestFixtures;
use App\Tests\Support\Translation\AssertsNoMissingTranslations;
use App\User\Domain\Entity\User;
use Cois\Plugin\EdVisit\Application\Catalog\MtsCatalogCuration;
use Cois\Plugin\EdVisit\Application\Catalog\MtsCatalogFirstSeenWriter;
use Cois\Plugin\EdVisit\Application\Statistics\EdVisitFactSources;
use Cois\Plugin\EdVisit\Domain\Entity\EdVisit;
use Cois\Plugin\EdVisit\Domain\Entity\EncounterTimes;
use Cois\Plugin\EdVisit\Domain\Entity\MtsAlias;
use Cois\Plugin\EdVisit\Domain\Entity\MtsDiagram;
use Cois\Plugin\EdVisit\Domain\Entity\MtsDiagramIndicator;
use Cois\Plugin\EdVisit\Domain\Entity\MtsIndicator;
use Cois\Plugin\EdVisit\Domain\Entity\Triage;
use Cois\Plugin\EdVisit\Domain\Enum\MtsCatalogKind;
use Cois\Plugin\EdVisit\Domain\Enum\MtsCategory;
use Cois\Plugin\EdVisit\Tests\Support\EdVisitDataFixtures;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * MTS glossary in the help (#1056): definitions for every registered user (#1541), counts of the initial triage
 * only for users with encounter access (VIEW_CASES or VIEW_AGGREGATES, ADR 028) and only for their
 * hospitals, shown exactly (#2876).
 *
 * Hospital A: 5 × orange/thoraxschmerz/heiss, 2 × yellow/thoraxschmerz/erbrechen,
 * 1 × yellow/thoraxschmerz without indicator, 1 × green/wunden/an uncatalogued indicator.
 * Hospital B: 7 × red/thoraxschmerz/grobe_fehlstellung, never visible to users of hospital A.
 */
#[ResetDatabase]
final class MtsGlossaryControllerTest extends WebTestCase
{
    use AssertsNoMissingTranslations;
    use EdVisitDataFixtures;
    use EncounterDataFixtures;
    use EncounterTestFixtures;
    private KernelBrowser $client;

    private Hospital $hospitalA;

    private Hospital $hospitalB;

    private int $visit = 0;

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->hospitalA = $this->hospital($this->user());
        $this->hospitalB = $this->hospital($this->user());

        $this->visits($this->hospitalA, 5, MtsCategory::Orange, 'thoraxschmerz', 'heiss');
        $this->visits($this->hospitalA, 2, MtsCategory::Yellow, 'thoraxschmerz', 'erbrechen');
        $this->visits($this->hospitalA, 1, MtsCategory::Yellow, 'thoraxschmerz', null);
        $this->visits($this->hospitalA, 1, MtsCategory::Green, 'wunden', 'neu_im_export');
        $this->visits($this->hospitalB, 7, MtsCategory::Red, 'thoraxschmerz', 'grobe_fehlstellung');
    }

    public function testGlossaryHubLinksTheMtsGlossary(): void
    {
        $this->client->loginUser($this->user(['ROLE_USER', 'ROLE_PARTICIPANT']));
        $crawler = $this->client->request(Request::METHOD_GET, '/help/glossary');

        self::assertResponseIsSuccessful();
        self::assertSame('/help/glossary/mts', $crawler->filter('[data-glossary-key="mts"]')->attr('href'));
    }

    public function testParticipantWithoutEncounterAccessSeesDefinitionsWithoutCounts(): void
    {
        $this->client->loginUser($this->user(['ROLE_USER', 'ROLE_PARTICIPANT']));
        $crawler = $this->overview();

        self::assertCount(5, $crawler->filter('[data-testid="mts-category"]'));
        self::assertCount(40, $crawler->filter('[data-testid="mts-diagram"]'));
        self::assertCount(70, $crawler->filter('[data-testid="mts-indicator"]'));
        self::assertSelectorTextContains('[data-testid="mts-category"][data-code="orange"]', '10 minutes');
        self::assertSelectorTextContains('[data-testid="mts-category"][data-code="blue"]', '120 minutes');
        // #1509: no separate code column; every row shows its code in one piece as a badge below the name.
        self::assertCount(0, $crawler->filter('table th')->reduce(static fn (Crawler $th): bool => 'Code' === trim($th->text())));
        foreach (['mts-category', 'mts-diagram', 'mts-indicator'] as $testid) {
            $rows = $crawler->filter(sprintf('[data-testid="%s"]', $testid));
            self::assertSame(
                $rows->each(static fn (Crawler $row): string => (string) $row->attr('data-code')),
                $rows->each(static fn (Crawler $row): string => trim($row->filter('[data-testid="mts-code"]')->text())),
                $testid,
            );
        }
        self::assertSelectorExists('[data-testid="mts-counts-none"]');
        self::assertSelectorNotExists('[data-testid="mts-count"]');

        $diagram = $this->diagram('thoraxschmerz');
        self::assertSelectorExists('[data-testid="mts-diagram-indicators-unavailable"]');
        self::assertCount(0, $diagram->filter('[data-testid="mts-indicator"]'));
        self::assertSelectorNotExists('[data-testid="mts-diagram-total"]');
    }

    /**
     * Each section links to the catalog variables that store its codes (#1507), triage and retriage, but only
     * for users who may see the ed_visit catalog object.
     */
    public function testSectionsLinkToTheCatalogVariablesThatStoreTheirCodes(): void
    {
        $this->client->loginUser($this->user(['ROLE_USER', 'ROLE_PARTICIPANT']));
        $this->overview();
        self::assertSelectorNotExists('[data-testid="glossary-catalog-usage"]');

        $this->client->loginUser($this->user(['ROLE_USER', 'ROLE_ADMIN', 'ROLE_PARTICIPANT', 'ROLE_ENCOUNTER_BETA']));
        $crawler = $this->overview();

        foreach ([
            'categories' => ['ed_visit.mts_category', 'ed_visit.retriage_category'],
            'diagrams' => ['ed_visit.mts_diagram', 'ed_visit.retriage_diagram'],
            'indicators' => ['ed_visit.mts_indicator', 'ed_visit.retriage_indicator'],
        ] as $section => $variables) {
            $usages = $crawler->filter('#'.$section.' [data-testid="glossary-catalog-usage"]');
            self::assertSame($variables, $usages->each(static fn (Crawler $usage): ?string => $usage->attr('data-variable-key')));
        }

        self::assertSame(
            '/help/data-catalog/ed_visit#ed-visit-mts-category',
            $crawler->filter('#categories [data-testid="glossary-catalog-usage"]')->first()->attr('href'),
        );
        self::assertSelectorTextContains('#categories [data-testid="glossary-catalog-usages"]', 'Stored as');
    }

    /**
     * The Analysis Explorer links the MTS dimensions to these sections (#1531).
     */
    public function testTheMtsDimensionsNameSectionsOfThisPage(): void
    {
        $this->client->loginUser($this->user(['ROLE_USER']));
        $crawler = $this->overview();
        $dimensions = array_filter(EdVisitFactSources::factSources()[0]->dimensions, static fn (FactDimension $dimension): bool => null !== $dimension->glossaryRoute);

        self::assertSame(['ed_visit.mts_category', 'ed_visit.mts_diagram'], array_column($dimensions, 'key'));
        foreach ($dimensions as $dimension) {
            self::assertRouteSame((string) $dimension->glossaryRoute);
            self::assertCount(1, $crawler->filter('#'.$dimension->glossarySection), $dimension->key);
        }
    }

    public function testBetaUserWithoutGrantSeesNoCounts(): void
    {
        $user = $this->user();
        $this->hospitalGrant($this->hospitalA, $user);
        $this->client->loginUser($user);

        $this->overview();
        self::assertSelectorExists('[data-testid="mts-counts-none"]');
        self::assertSelectorNotExists('[data-testid="mts-count"]');
    }

    public function testCaseViewerSeesCountsOfTheOwnHospitalOnly(): void
    {
        $viewer = $this->user();
        $this->hospitalGrant($this->hospitalA, $viewer);
        $this->encounterGrant($this->hospitalA, $viewer, [EncounterGrantAction::ViewCases]);
        $this->client->loginUser($viewer);

        $crawler = $this->overview();
        self::assertSelectorTextContains('[data-testid="mts-counts-scope"]', 'the hospital');
        self::assertSame('5', $this->shownCount($crawler, 'mts-category', 'orange'));
        self::assertSame('3', $this->shownCount($crawler, 'mts-category', 'yellow'), '2 with erbrechen, 1 without indicator.');
        self::assertSame('1', $this->shownCount($crawler, 'mts-category', 'green'));
        self::assertSame('–', $this->shownCount($crawler, 'mts-category', 'red'), 'The 7 red visits of hospital B are not counted.');
        self::assertSame('8', $this->shownCount($crawler, 'mts-diagram', 'thoraxschmerz'));
        self::assertSame('1', $this->shownCount($crawler, 'mts-diagram', 'wunden'));
        self::assertSame('5', $this->shownCount($crawler, 'mts-indicator', 'heiss'));
        self::assertSame('–', $this->shownCount($crawler, 'mts-indicator', 'grobe_fehlstellung'));

        $diagram = $this->diagram('thoraxschmerz');
        self::assertSame('8', trim($diagram->filter('[data-testid="mts-diagram-total"]')->text()));
        self::assertSame(['erbrechen', 'heiss', ''], $this->indicatorCodes($diagram));
        self::assertSame('2', $this->shownCount($diagram, 'mts-indicator', 'erbrechen'));
        self::assertSame('5', $this->shownCount($diagram, 'mts-indicator', 'heiss'));
        self::assertSame('1', $this->shownCount($diagram, 'mts-indicator', ''), 'One visit without indicator.');
    }

    public function testDiagramPageFiltersIndicatorsByNameOrCode(): void
    {
        $viewer = $this->user();
        $this->encounterGrant($this->hospitalA, $viewer, [EncounterGrantAction::ViewCases]);
        $this->client->loginUser($viewer);

        self::assertSame(['heiss'], $this->indicatorCodes($this->diagram('thoraxschmerz', 'Heiß')));
        self::assertSame(['erbrechen'], $this->indicatorCodes($this->diagram('thoraxschmerz', 'erbre')));

        $this->diagram('thoraxschmerz', 'nothing');
        self::assertSelectorExists('[data-testid="mts-diagram-indicators-no-match"]');

        $wounds = $this->diagram('wunden');
        self::assertSame(['neu_im_export'], $this->indicatorCodes($wounds));
        self::assertSelectorTextContains('[data-testid="mts-indicator"][data-code="neu_im_export"]', 'not in the catalog');

        $this->diagram('kopfschmerz');
        self::assertSelectorExists('[data-testid="mts-diagram-indicators-empty"]');
    }

    public function testOwnerWithAnyGrantSeesAggregatesButUploaderWithoutStatisticsDoesNot(): void
    {
        $owner = $this->hospitalA->getOwner();
        self::assertInstanceOf(User::class, $owner);
        $this->encounterGrant($this->hospitalA, $owner, [EncounterGrantAction::Upload]);
        $this->client->loginUser($owner);
        self::assertSame('8', $this->shownCount($this->overview(), 'mts-diagram', 'thoraxschmerz'));

        $uploader = $this->user();
        $this->hospitalGrant($this->hospitalA, $uploader);
        $this->encounterGrant($this->hospitalA, $uploader, [EncounterGrantAction::Upload]);
        $this->client->loginUser($uploader);
        $this->overview();
        self::assertSelectorExists('[data-testid="mts-counts-none"]', 'UPLOAD with only the VIEW hospital permission gives no aggregates.');
    }

    public function testAdministratorSeesCountsOfAllHospitals(): void
    {
        $this->client->loginUser($this->admin());

        $crawler = $this->overview();
        self::assertSelectorExists('[data-testid="mts-counts-scope"]');
        self::assertSame('7', $this->shownCount($crawler, 'mts-category', 'red'));
        self::assertSame('15', $this->shownCount($crawler, 'mts-diagram', 'thoraxschmerz'));
    }

    /**
     * Encounters keep the code as sent; the glossary counts alias codes with their target (ADR 032).
     * Hospital A adds 2 × brustschmerz/heiss_alt: thoraxschmerz 8 + 2 = 10 and heiss 5 + 2 = 7.
     */
    public function testAliasCodesAreCountedWithTheirTarget(): void
    {
        $curation = self::getContainer()->get(MtsCatalogCuration::class);
        $curation->createAlias(new MtsAlias(MtsCatalogKind::Diagram, '', 'Brustschmerz', 'thoraxschmerz'));
        $curation->createAlias(new MtsAlias(MtsCatalogKind::Indicator, '', 'Heiss alt', 'heiss'));
        $this->visits($this->hospitalA, 2, MtsCategory::Orange, 'brustschmerz', 'heiss_alt');
        $viewer = $this->user();
        $this->encounterGrant($this->hospitalA, $viewer, [EncounterGrantAction::ViewCases]);
        $this->client->loginUser($viewer);

        $crawler = $this->overview();
        self::assertSame('10', $this->shownCount($crawler, 'mts-diagram', 'thoraxschmerz'));
        self::assertSame('7', $this->shownCount($crawler, 'mts-indicator', 'heiss'));
        self::assertCount(0, $crawler->filter('[data-testid="mts-diagram"][data-code="brustschmerz"]'), 'an alias is no row of its own');

        $diagram = $this->diagram('thoraxschmerz');
        self::assertSame('10', trim($diagram->filter('[data-testid="mts-diagram-total"]')->text()));
        self::assertSame(['erbrechen', 'heiss', ''], $this->indicatorCodes($diagram));
        self::assertSame('7', $this->shownCount($diagram, 'mts-indicator', 'heiss'));

        $alias = $this->diagram('brustschmerz');
        self::assertSame('10', trim($alias->filter('[data-testid="mts-diagram-total"]')->text()), 'the alias code shows its target');
    }

    /**
     * Diagram pages list the indicators assigned in the catalog (definitions, #1157) for every participant; users with
     * encounter access also see the indicators seen with the diagram, with counts. Assigned to thoraxschmerz:
     * grobe_fehlstellung (seen only in hospital B) and heiss (5 × in hospital A).
     */
    public function testDiagramPageListsTheAssignedIndicators(): void
    {
        $this->assign('thoraxschmerz', 'heiss');
        $this->assign('thoraxschmerz', 'grobe_fehlstellung');

        $this->client->loginUser($this->user(['ROLE_USER', 'ROLE_PARTICIPANT']));
        $definition = $this->diagram('thoraxschmerz');
        self::assertSame(['grobe_fehlstellung', 'heiss'], $this->indicatorCodes($definition));
        self::assertSelectorTextContains('[data-testid="mts-diagram-indicators-source"]', 'Indicators assigned to this diagram in the catalog.');
        self::assertSelectorNotExists('[data-testid="mts-count"]');
        self::assertSelectorNotExists('[data-testid="mts-indicator-not-assigned"]');
        self::assertSelectorTextContains('[data-testid="mts-indicator"][data-code="heiss"]', 'Heiß');

        $viewer = $this->user();
        $this->encounterGrant($this->hospitalA, $viewer, [EncounterGrantAction::ViewCases]);
        $this->client->loginUser($viewer);
        $counted = $this->diagram('thoraxschmerz');
        self::assertSame(['erbrechen', 'grobe_fehlstellung', 'heiss', ''], $this->indicatorCodes($counted));
        self::assertSame('5', $this->shownCount($counted, 'mts-indicator', 'heiss'));
        self::assertSame('–', $this->shownCount($counted, 'mts-indicator', 'grobe_fehlstellung'), 'the 7 visits of hospital B are not counted');
        self::assertSame('2', $this->shownCount($counted, 'mts-indicator', 'erbrechen'));
        self::assertCount(1, $counted->filter('[data-testid="mts-indicator-not-assigned"]'));
        self::assertSelectorExists('[data-testid="mts-indicator"][data-code="erbrechen"] [data-testid="mts-indicator-not-assigned"]');

        // Without assignments, seen indicators carry no mark.
        self::assertCount(0, $this->diagram('wunden')->filter('[data-testid="mts-indicator-not-assigned"]'));
    }

    /**
     * A provisional entry created by an import (#1157) is a normal catalog entry: listed with its code as name.
     */
    public function testProvisionalEntriesAppearWithTheirCodeAsName(): void
    {
        $this->visits($this->hospitalA, 1, MtsCategory::Green, 'neues_diagramm', null);
        self::getContainer()->get(MtsCatalogFirstSeenWriter::class)
            ->record(MtsCatalogKind::Diagram, ['neues_diagramm' => new \DateTimeImmutable('2026-11-14 09:00')]);

        $this->client->loginUser($this->user(['ROLE_USER', 'ROLE_PARTICIPANT']));
        $crawler = $this->overview();
        self::assertCount(41, $crawler->filter('[data-testid="mts-diagram"]'));
        self::assertSelectorTextContains('[data-testid="mts-diagram"][data-code="neues_diagramm"]', 'neues_diagramm');
        $this->diagram('neues_diagramm');
    }

    public function testEnglishShowsWellKnownDiagramNamesAndGermanIndicatorNames(): void
    {
        $this->client->loginUser($this->user(['ROLE_USER', 'ROLE_PARTICIPANT']));
        $this->overview();

        self::assertSelectorTextContains('[data-testid="mts-diagram"][data-code="thoraxschmerz"]', 'Chest pain');
        self::assertSelectorTextContains('[data-testid="mts-diagram"][data-code="thoraxschmerz"]', 'Thoraxschmerz');
        self::assertSelectorTextContains('[data-testid="mts-diagram"][data-code="generelle_indikatoren"]', 'Generelle Indikatoren');
        self::assertSelectorTextContains('[data-testid="mts-indicator"][data-code="heiss"]', 'Heiß');
        self::assertSelectorTextContains('[data-testid="mts-category"][data-code="red"]', 'Immediate');
    }

    public function testGermanPagesHaveNoMissingTranslations(): void
    {
        $viewer = $this->user();
        $this->encounterGrant($this->hospitalA, $viewer, [EncounterGrantAction::ViewCases]);
        $this->client->loginUser($viewer);
        $this->client->enableProfiler();
        $crawler = $this->client->request(Request::METHOD_GET, '/help/glossary/mts', server: ['HTTP_Accept-Language' => 'de-DE,de;q=0.9']);

        self::assertResponseIsSuccessful();
        $this->assertNoMissingTranslations($this->client->getProfile());
        self::assertSame('Thoraxschmerz', trim($crawler->filter('[data-testid="mts-diagram"][data-code="thoraxschmerz"] a')->text()));
        self::assertSelectorTextContains('[data-testid="mts-category"][data-code="red"]', 'Sofort');

        $this->client->enableProfiler();
        $this->client->request(Request::METHOD_GET, '/help/glossary/mts/diagram/thoraxschmerz', server: ['HTTP_Accept-Language' => 'de-DE,de;q=0.9']);
        self::assertResponseIsSuccessful();
        $this->assertNoMissingTranslations($this->client->getProfile());
    }

    public function testUnknownDiagramIsNotFound(): void
    {
        $this->client->loginUser($this->user(['ROLE_USER', 'ROLE_PARTICIPANT']));
        $this->client->request(Request::METHOD_GET, '/help/glossary/mts/diagram/no_such_diagram');

        self::assertResponseStatusCodeSame(404);
    }

    /**
     * #1541: every registered user reads the definitions; counts stay with encounter access, "Stored as" links with
     * the data catalog (participants).
     */
    public function testARegisteredUserSeesDefinitionsWithoutCountsOrCatalogLinks(): void
    {
        $this->client->loginUser($this->user(['ROLE_USER']));
        $crawler = $this->overview();

        self::assertCount(5, $crawler->filter('[data-testid="mts-category"]'));
        self::assertSelectorExists('[data-testid="mts-counts-none"]');
        self::assertSelectorNotExists('[data-testid="mts-count"]');
        self::assertSelectorNotExists('[data-testid="glossary-catalog-usage"]');

        $this->diagram('thoraxschmerz');
        self::assertSelectorNotExists('[data-testid="mts-diagram-total"]');
    }

    /**
     * Encounter access without the participant role: the counts follow the encounter grants as before, the
     * "Stored as" links stay hidden because the data catalog needs the participant role (#1541).
     */
    public function testACaseViewerWithoutParticipantRoleSeesCountsButNoCatalogLinks(): void
    {
        $viewer = $this->user(['ROLE_USER', 'ROLE_ENCOUNTER_BETA']);
        $this->hospitalGrant($this->hospitalA, $viewer);
        $this->encounterGrant($this->hospitalA, $viewer, [EncounterGrantAction::ViewCases]);
        $this->client->loginUser($viewer);

        $crawler = $this->overview();

        self::assertSame('5', $this->shownCount($crawler, 'mts-category', 'orange'));
        self::assertSelectorNotExists('[data-testid="glossary-catalog-usage"]');
    }

    private function overview(): Crawler
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/help/glossary/mts', server: ['HTTP_Accept-Language' => 'en']);
        self::assertResponseIsSuccessful();

        return $crawler;
    }

    private function diagram(string $code, ?string $filter = null): Crawler
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/help/glossary/mts/diagram/'.$code, null === $filter ? [] : ['q' => $filter], server: ['HTTP_Accept-Language' => 'en']);
        self::assertResponseIsSuccessful();

        return $crawler;
    }

    private function shownCount(Crawler $crawler, string $row, string $code): string
    {
        return trim($crawler->filter(sprintf('[data-testid="%s"][data-code="%s"] [data-testid="mts-count"]', $row, $code))->text());
    }

    /**
     * @return list<string>
     */
    private function indicatorCodes(Crawler $crawler): array
    {
        return $crawler->filter('[data-testid="mts-diagram-indicators"] [data-testid="mts-indicator"]')->each(
            static fn (Crawler $row): string => (string) $row->attr('data-code'),
        );
    }

    private function assign(string $diagram, string $indicator): void
    {
        $em = $this->entityManager();
        $assignment = new MtsDiagramIndicator(
            $em->getRepository(MtsDiagram::class)->findOneBy(['code' => $diagram]),
            $em->getRepository(MtsIndicator::class)->findOneBy(['code' => $indicator]),
        );
        self::getContainer()->get(MtsCatalogCuration::class)->assign($assignment);
    }

    private function visits(Hospital $hospital, int $count, MtsCategory $category, string $diagram, ?string $indicator): void
    {
        $import = $this->encounterImport($hospital, 'MTS glossary '.$this->visit);
        for ($i = 0; $i < $count; ++$i) {
            ++$this->visit;
            $this->encounterRepository()->insertIfNew(new EdVisit(
                hospital: $hospital,
                import: $import,
                keyGeneration: 1,
                visitFingerprint: hash('sha256', 'visit|'.$this->visit),
                caseKey: hash('sha256', 'case|'.$this->visit),
                age: 54,
                gender: Gender::Female,
                times: new EncounterTimes(firstAssessmentContactAt: new \DateTimeImmutable('2026-10-01 08:15')->modify('+'.$this->visit.' hours')),
                triage: new Triage($category, $diagram, $indicator),
            ));
        }
    }
}
