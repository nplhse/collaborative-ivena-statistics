<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Twig;

use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\Statistics\CaseFlow\Application\DTO\CaseFlowKpiSet;
use App\Statistics\ClosedDepartmentAssignments\Application\DTO\ClosedDepartmentTransportStats;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Translation\LocaleSwitcher;
use Twig\Environment;

/**
 * #2869: a mean from too few values shows its text instead of a number; a shown mean names its number of values.
 */
final class MeanTransportObservationsTemplateTest extends KernelTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        self::getContainer()->get(LocaleSwitcher::class)->setLocale('en');
    }

    #[\Override]
    protected function tearDown(): void
    {
        if (self::$booted) {
            self::getContainer()->get(LocaleSwitcher::class)->reset();
        }

        parent::tearDown();
    }

    public function testCaseFlowTileShowsTheValuesTextOfAHiddenMean(): void
    {
        $tile = $this->caseFlowTile(new CaseFlowKpiSet(50, 40.0, null, meanTransportSuppressionLabel: '< 3 hospitals with values'));

        self::assertStringContainsString('< 3 hospitals with values', $tile->text());
        self::assertStringNotContainsString('min', $tile->text());
    }

    public function testCaseFlowTileNamesTheValuesOfAShownMean(): void
    {
        $tile = $this->caseFlowTile(new CaseFlowKpiSet(50, 40.0, 18.4, meanTransportObservations: 37));

        self::assertStringContainsString('18.4', $tile->text());
        self::assertStringContainsString('from 37 values', $tile->text());
    }

    public function testClosedDepartmentTransportShowsTextAndValuesPerSide(): void
    {
        $html = self::getContainer()->get(Environment::class)->render('@Statistics/closed_department_assignments/_transport.html.twig', [
            'dashboard' => ['transport' => new ClosedDepartmentTransportStats(
                null,
                15.0,
                null,
                [],
                [],
                [],
                closedMeanSuppressionLabel: '< 10 values',
                regularMeanObservations: 40,
            )],
            'chartPayload' => ['transport' => ['closedShares' => [], 'totalShares' => [], 'closedSuppressedLabels' => [], 'totalSuppressedLabels' => []]],
            'statisticsFilter' => new StatisticsFilter(StatisticsFilterScope::Public, null, null, StatisticsFilterPeriod::AllTime),
        ]);
        $card = new Crawler($html)->filter('[data-testid="stats-closed-department-transport"]');

        self::assertSame('< 10 values', trim($card->filter('[data-testid="stats-closed-department-transport-closed-hidden"]')->text()));
        self::assertStringContainsString('from 40 values', $card->text());
    }

    private function caseFlowTile(CaseFlowKpiSet $kpis): Crawler
    {
        $html = self::getContainer()->get(Environment::class)->render('@Statistics/case_flow/_summary_deck.html.twig', [
            'dashboard' => ['kpis' => $kpis],
        ]);

        return new Crawler($html)->filter('[data-testid="stats-case-flow-mean-transport"]');
    }
}
