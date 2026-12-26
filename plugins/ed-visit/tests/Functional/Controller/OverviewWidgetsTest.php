<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Tests\Functional\Controller;

use App\Encounter\Domain\Enum\EncounterGrantAction;
use App\Tests\Support\Encounter\EncounterDataFixtures;
use App\Tests\Support\Encounter\EncounterTestFixtures;
use Cois\Plugin\EdVisit\Tests\Support\MatchingDataFixtures;
use Cois\Plugin\EdVisit\Tests\Support\OverviewDataFixtures;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * The cards of the ED visit on the statistics overview (#2844). October 2026 holds all 11 visits of OverviewDataFixtures.
 */
#[ResetDatabase]
final class OverviewWidgetsTest extends WebTestCase
{
    use EncounterDataFixtures;
    use EncounterTestFixtures;
    use MatchingDataFixtures;
    use OverviewDataFixtures;

    public function testTheOwnerSeesTheFiguresOfTheHospital(): void
    {
        $client = self::createClient();
        $owner = $this->user();
        $hospital = $this->hospital($owner);
        $visits = $this->loadOverviewData($hospital, $this->hospital($this->user()), $this->user());
        foreach (['V1' => 'schock', 'V2' => 'schock', 'V4' => 'erbrechen'] as $visit => $indicator) {
            $this->encounterEntityManager()->getConnection()->update('ed_visit', ['mts_indicator' => $indicator], ['encounter_id' => $visits[$visit]]);
        }
        $this->encounterGrant($hospital, $owner, [EncounterGrantAction::ViewCases], 'ed_visit');
        $client->loginUser($owner);

        $crawler = $client->request(Request::METHOD_GET, '/statistics/overview/widgets/ed_visit?scope=my_hospitals&period=month&year=2026&month=10');

        self::assertResponseIsSuccessful();
        self::assertSame('Immediate 3 27.3%', $this->rows($crawler, 'ed_visit.mts_categories')[0], 'V1, B1 and B4 of 11 visits.');
        self::assertContains('Ambulance 5 45.5%', $this->rows($crawler, 'ed_visit.arrival_modes'), 'V1–V3, B1 and B4.');
        self::assertSame([
            '1 Schock 2 18.2%',
            '2 Erbrechen 1 9.1%',
        ], $this->rows($crawler, 'ed_visit.top_mts_indicators'), 'Of 11 visits; the 8 without an indicator have no row.');
        self::assertSelectorTextSame('[data-testid="stats-widget-ed_visit.mean_time_to_physician"] .h1', '57 min');
        self::assertSame(['Very urgent 144 150 160 170 176'], $this->rows($crawler, 'ed_visit.physician_to_discharge'), 'V2 and V3; the other categories have only one valid duration.');
        $chart = json_decode((string) $crawler->filter('[data-controller="encounter-overview-chart"]')->attr('data-encounter-overview-chart-chart-value'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($chart);
        self::assertSame([['x' => 'Very urgent', 'y' => [144, 150, 160, 170, 176]]], $chart['series'][0]['data'], 'A list from index 0, also when the first category has no box.');
        self::assertSame(['Very urgent', '10th percentile (min): 144'], \array_slice($chart['tooltips'][0], 0, 2), 'The tooltip names the category of its values.');
    }

    /**
     * @return list<string>
     */
    private function rows(Crawler $crawler, string $widget): array
    {
        return array_values($crawler->filter(\sprintf('[data-testid="%s-row"]', $widget))->each(
            static fn (Crawler $row): string => trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', $row->text(normalizeWhitespace: false))),
        ));
    }
}
