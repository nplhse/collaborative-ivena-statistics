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

    /**
     * #2996: a chart without a value that may be shown says so; the figures in the actions and the footer stay.
     */
    public function testCardWithOnlyHiddenValuesNamesThemAndKeepsItsActionsAndFooter(): void
    {
        $twig = self::getContainer()->get('twig');
        self::assertInstanceOf(Environment::class, $twig);
        $crawler = new Crawler($twig->createTemplate(<<<'TWIG'
            <twig:ChartCard title="Age groups" allHidden download data-testid="cases" data-controller="demo-chart">
                <twig:block name="actions"><span class="median">Median age</span></twig:block>
                <twig:block name="hiddenActions"><button type="button">Change period</button></twig:block>
                <div data-demo-chart-target="chart">41</div>
                <twig:block name="footer"><a href="/details">Details</a></twig:block>
            </twig:ChartCard>
            TWIG)->render());

        $card = $crawler->filter('[data-testid="cases"]');
        self::assertSame(
            ['Age groups', null, 'All values hidden Too few cases or hospitals to show values here. Change period', 1, 1, 1, 0, 0],
            [
                $card->filter('.card-title')->text(),
                $card->attr('data-controller'),
                trim((string) preg_replace('/\s+/', ' ', $card->filter('[data-testid="chart-card-all-hidden"]')->text())),
                $card->filter('.withheld-placeholder')->count(),
                $card->filter('.card-actions .median')->count(),
                $card->filter('.card-footer a')->count(),
                $card->filter('[data-demo-chart-target]')->count(),
                $card->filter('[data-testid="chart-card-download"]')->count(),
            ],
        );
    }

    private const string DOWNLOAD_TEMPLATE = <<<'TWIG'
        <twig:ChartCard title="Cases over time" :withheld="withheld" download data-testid="cases" data-controller="demo-chart">
            <twig:block name="actions"><button type="button">Mode</button></twig:block>
            <div class="chart-lg" data-demo-chart-target="chart"></div>
        </twig:ChartCard>
        <twig:ChartCard :withheld="withheld" download downloadTitle="Transport time" downloadContext="Hospital A · 2025" data-testid="linked">
            <twig:block name="header"><h3 class="card-title mb-0"><a href="/insights">Transport time</a></h3></twig:block>
            <div class="chart-sm"></div>
        </twig:ChartCard>
        <twig:ChartCard title="No download" :headingLevel="3" data-testid="plain"><div class="chart-sm"></div></twig:ChartCard>
        TWIG;

    /**
     * #2356: the download action sits next to the card's own actions, or after a custom header, and connects the
     * card to the chart-download controller with the title and the "created on" text for the image.
     */
    public function testDownloadableCardOffersTheDownloadAction(): void
    {
        $crawler = $this->renderDownload(false);

        $card = $crawler->filter('[data-testid="cases"]');
        $linked = $crawler->filter('[data-testid="linked"]');
        self::assertSame(
            ['chart-download demo-chart', 'Cases over time', 'Created on {date}', null, 2, 'Download as image (PNG)', 'hidden', 'button'],
            [
                $card->attr('data-controller'),
                $card->attr('data-chart-download-title-value'),
                $card->attr('data-chart-download-created-value'),
                $card->attr('data-chart-download-context-value'),
                $card->filter('.card-actions button')->count(),
                $card->filter('[data-testid="chart-card-download"]')->attr('aria-label'),
                // Hidden until a chart is drawn in the card, so an empty chart offers no download.
                null === $card->filter('[data-testid="chart-card-download"]')->attr('hidden') ? 'shown' : 'hidden',
                $card->filter('[data-testid="chart-card-download"]')->attr('data-chart-download-target'),
            ],
        );
        self::assertSame(
            ['chart-download', 'Transport time', 'Hospital A · 2025', 1, 1],
            [
                $linked->attr('data-controller'),
                $linked->attr('data-chart-download-title-value'),
                $linked->attr('data-chart-download-context-value'),
                $linked->filter('.card-header .card-title a')->count(),
                $linked->filter('.card-header .card-actions [data-testid="chart-card-download"]')->count(),
            ],
        );
        self::assertCount(0, $crawler->filter('[data-testid="plain"] [data-testid="chart-card-download"]'));
    }

    public function testWithheldCardHasNoDownloadAction(): void
    {
        $crawler = $this->renderDownload(true);

        foreach (['cases', 'linked'] as $id) {
            $card = $crawler->filter(\sprintf('[data-testid="%s"]', $id));
            self::assertSame(
                [0, null, null],
                [
                    $card->filter('[data-testid="chart-card-download"]')->count(),
                    $card->attr('data-controller'),
                    $card->attr('data-chart-download-title-value'),
                ],
                $id,
            );
        }
    }

    private function renderDownload(bool $withheld): Crawler
    {
        $twig = self::getContainer()->get(Environment::class);

        return new Crawler($twig->createTemplate(self::DOWNLOAD_TEMPLATE)->render(['withheld' => $withheld]));
    }

    private function render(bool $withheld): Crawler
    {
        $twig = self::getContainer()->get(Environment::class);

        return new Crawler($twig->createTemplate(self::TEMPLATE)->render(['withheld' => $withheld]));
    }

    public function testTheTitleHasTheGivenHeadingLevel(): void
    {
        $crawler = $this->renderDownload(false);

        self::assertSame(
            ['h2', 'h3'],
            [
                $crawler->filter('[data-testid="cases"] .card-title')->nodeName(),
                $crawler->filter('[data-testid="plain"] .card-title')->nodeName(),
            ],
        );
    }
}
