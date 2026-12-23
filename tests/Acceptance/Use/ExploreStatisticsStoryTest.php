<?php

declare(strict_types=1);

namespace App\Tests\Acceptance\Use;

use App\Tests\Acceptance\AcceptanceTestCase;
use App\Tests\Acceptance\Data\ArrangesHospitalWithCatalog;
use App\Tests\Statistics\Support\SeedsExplorerSystemViewsTrait;
use PHPUnit\Framework\Attributes\Group;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * As the owner of a hospital, I open the statistics, switch from all hospitals to my hospital and from all time to
 * one quarter, open analyses in the explorer from the overview cards and download a table as CSV.
 *
 * The upload of the allocation fixture brings 4 allocations from January to March 2025, aged 34, 64, 74 and 79. So
 * the first quarter of 2025 has 4 allocations, the second none, and the age groups are 30–39: 1, 60–69: 1, 70–79: 2.
 */
#[Group('acceptance')]
#[ResetDatabase]
final class ExploreStatisticsStoryTest extends AcceptanceTestCase
{
    use ArrangesHospitalWithCatalog;
    use SeedsExplorerSystemViewsTrait;

    public function testAnOwnerNarrowsTheStatisticsAndDownloadsAnAnalysisAsCsv(): void
    {
        // The explorer views are system data that the deployment syncs (app:statistics:explorer-views:sync --apply).
        $this->seedExplorerSystemViews();
        $hospital = $this->hospitalOwnedBy('alice');
        $browser = $this->loginWithConsent($this->browser(), 'alice');
        $this->upload($browser, $hospital, 'First quarter', 'Allocation', 'allocations.csv');

        // The analysis context of the page sets scope and period by script; the test opens the same addresses.
        $quarter = static fn (int $number): string => sprintf('/statistics/?scope=hospital:%d&period=quarter&year=2025&quarter=%d', $hospital->getId(), $number);
        $browser
            ->visit('/statistics/?scope=public&period=all')
            ->assertSeeIn('[data-testid="stats-analysis-context-location"]', 'All allocations')
            ->assertSee('Total allocations 4')
            ->visit($quarter(2))
            ->assertSeeIn('[data-testid="stats-analysis-context-period-summary"]', 'Q2 2025')
            ->assertSeeIn('[data-testid="stats-overview-empty"]', 'No cases for this selection')
            ->visit($quarter(1))
            ->assertSeeIn('[data-testid="stats-analysis-context-location"]', 'My hospitals')
            ->assertSeeIn('[data-testid="stats-analysis-context-period-summary"]', 'Q1 2025')
            ->assertSee('Total allocations 4')
            // #1875: the card links into saved explorer views keep the hospital and the quarter, like the age groups.
            ->click('[data-testid="stats-cross-nav-overview-gender"]')
            ->assertSeeIn('[data-testid="stats-analysis-explorer-context-location"]', 'KH Test')
            ->assertSeeIn('[data-testid="stats-analysis-explorer-context-period"]', 'Q1 2025')
            ->visit($quarter(1))
            ->click('[data-testid="stats-cross-nav-overview-age-groups"]')
            ->assertSeeIn('[data-testid="stats-analysis-explorer-context-location"]', 'KH Test')
            ->assertSeeIn('[data-testid="stats-analysis-explorer-context-period"]', 'Q1 2025')
        ;

        // The CSV button sits outside its form (form="…"); the test submits that form.
        $browser->client()->submit($browser->crawler()->filter('#analysis-explorer-export-csv-form')->form());
        $response = $browser->client()->getInternalResponse();
        self::assertSame(200, $response->getStatusCode());
        $rows = array_map(static fn (string $line): array => str_getcsv(trim($line, "\u{FEFF}"), escape: ''), preg_split('/\R/', trim($response->getContent())) ?: []);
        self::assertSame([['Age group', 'Allocations'], ['30–39', '1'], ['60–69', '1'], ['70–79', '2'], ['Total', '4']], $rows);
    }
}
