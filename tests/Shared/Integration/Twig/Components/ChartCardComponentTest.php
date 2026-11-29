<?php

declare(strict_types=1);

namespace App\Tests\Shared\Integration\Twig\Components;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Twig\Environment;

final class ChartCardComponentTest extends KernelTestCase
{
    private const string TEMPLATE = <<<'TWIG'
        <twig:ChartCard title="Cases over time" chart="heatmap" :withheld="withheld" data-testid="cases" data-controller="demo-chart" data-demo-chart-payload-value="[41,17]">
            <twig:block name="actions"><button type="button">Mode</button></twig:block>
            <div class="chart-lg" data-demo-chart-target="chart">41</div>
            <twig:block name="footer"><a href="/details">Details</a></twig:block>
        </twig:ChartCard>
        TWIG;

    public function testVisibleCardRendersItsChartActionsFooterAndAttributes(): void
    {
        $crawler = $this->render(false);

        $card = $crawler->filter('[data-testid="cases"]');
        self::assertSame(
            ['Cases over time', 'demo-chart', '[41,17]', 1, 1, 1, 0],
            [
                $card->filter('.card-title')->text(),
                $card->attr('data-controller'),
                $card->attr('data-demo-chart-payload-value'),
                $card->filter('[data-demo-chart-target="chart"]')->count(),
                $card->filter('.card-actions button')->count(),
                $card->filter('.card-footer a')->count(),
                $card->filter('.withheld-placeholder')->count(),
            ],
        );
    }

    public function testWithheldCardKeepsItsTitleAndDropsChartActionsFooterAndDataAttributes(): void
    {
        $crawler = $this->render(true);

        $card = $crawler->filter('[data-testid="cases"]');
        self::assertSame(
            ['Cases over time', null, null, 0, 0, 0, 1, 0],
            [
                $card->filter('.card-title')->text(),
                $card->attr('data-controller'),
                $card->attr('data-demo-chart-payload-value'),
                $card->filter('[data-demo-chart-target]')->count(),
                $card->filter('.card-actions')->count(),
                $card->filter('.card-footer')->count(),
                $card->filter('[data-placeholder-chart="heatmap"]')->count(),
                preg_match('/\d/', $card->filter('.card-body')->text('')),
            ],
        );
    }

    private function render(bool $withheld): Crawler
    {
        $twig = self::getContainer()->get(Environment::class);

        return new Crawler($twig->createTemplate(self::TEMPLATE)->render(['withheld' => $withheld]));
    }
}
