<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Twig;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Twig\Environment;

final class ComparisonWithheldTemplateTest extends KernelTestCase
{
    public function testNoticeListsTheActiveFiltersAndOffersReset(): void
    {
        $crawler = $this->render('@Statistics/_comparison_withheld_notice.html.twig', [
            'statsFilterDrawer' => ['activeCount' => 1, 'badges' => [['label' => 'Urgency', 'value' => 'SK1']]],
            'statsFilterDrawerResetUrl' => '/statistics/top-lists/departments?scope=state&state=1',
        ]);

        self::assertSame(
            ['Not enough hospitals for this selection', 'Urgency: SK1', '/statistics/top-lists/departments?scope=state&state=1'],
            [
                trim($crawler->filter('.alert-heading')->text()),
                trim($crawler->filter('[data-testid="stats-comparison-withheld-filters"] .badge')->text()),
                $crawler->filter('[data-testid="stats-comparison-withheld-reset"]')->attr('href'),
            ],
        );
    }

    public function testNoticeWithoutFilterDrawerShowsOnlyTheText(): void
    {
        $crawler = $this->render('@Statistics/_comparison_withheld_notice.html.twig', []);

        self::assertSame(
            [1, 0, 0],
            [
                $crawler->filter('[data-testid="stats-comparison-withheld"]')->count(),
                $crawler->filter('[data-testid="stats-comparison-withheld-filters"]')->count(),
                $crawler->filter('[data-testid="stats-comparison-withheld-reset"]')->count(),
            ],
        );
    }

    public function testWithheldDashboardKeepsTheCardTitlesAndRendersNoChartData(): void
    {
        $crawler = $this->render('@Statistics/dashboard/_withheld.html.twig', []);

        self::assertSame(
            [1, 5, 0, 0],
            [
                $crawler->filter('[data-testid="stats-comparison-withheld"]')->count(),
                $crawler->filter('.card-title')->count(),
                $crawler->filter('[data-controller], turbo-frame')->count(),
                preg_match('/\d/', $crawler->filter('.withheld-placeholder')->text('')),
            ],
        );
    }

    /** @param array<string, mixed> $context */
    private function render(string $template, array $context): Crawler
    {
        $twig = self::getContainer()->get('twig');
        self::assertInstanceOf(Environment::class, $twig);

        return new Crawler($twig->render($template, $context));
    }
}
