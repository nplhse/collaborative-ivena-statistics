<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Twig;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Twig\Environment;

final class ExplorerChartRowLimitTemplateTest extends KernelTestCase
{
    public function testButtonGroupAndDropdownOfferTheSameChoicesAndMarkTheCurrentOne(): void
    {
        self::bootKernel();
        $html = self::getContainer()->get(Environment::class)->render(
            '@Statistics/analysis_explorer/_chart_row_limit_controls.html.twig',
            ['chartRowLimit' => '5'],
        );

        $crawler = new Crawler($html);
        $group = $crawler->filter('[data-testid="stats-analysis-explorer-chart-row-limit"] button');
        $items = $crawler->filter('.dropdown-item');

        self::assertSame(['all', '5', '10'], $group->extract(['data-live-limit-param']));
        self::assertSame(['false', 'true', 'false'], $group->extract(['aria-pressed']));
        self::assertSame(['all', '5', '10'], $items->extract(['data-live-limit-param']));
        self::assertSame(['false', 'true', 'false'], $items->extract(['aria-pressed']));
        self::assertSame(
            'Rows shown: Top 5',
            $crawler->filter('[data-testid="stats-analysis-explorer-chart-row-limit-menu"]')->text(),
        );
    }
}
