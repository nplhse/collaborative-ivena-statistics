<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Twig;

use App\Statistics\Application\Overview\Dto\OverviewSelfBenchmarkFrameViewModel;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Twig\Environment;

final class OverviewSelfBenchmarkFrameTemplateTest extends KernelTestCase
{
    /**
     * #3297: only viewers who may see the data of every hospital of the scope read that data is missing.
     */
    public function testTheReasonForAMissingComparisonDependsOnTheViewer(): void
    {
        self::assertSame('No comparison with the previous period, because data is missing there.', $this->caption(true));
        self::assertSame('There is no comparison with the previous period.', $this->caption(false));
    }

    private function caption(bool $namesMissingData): string
    {
        $html = self::getContainer()->get(Environment::class)->render('@Statistics/dashboard/_overview_self_benchmark_frame.html.twig', [
            'selfBenchmarkFrame' => new OverviewSelfBenchmarkFrameViewModel([], [], false, '', comparisonLacksData: true, namesMissingData: $namesMissingData),
        ]);

        return new Crawler($html)->filter('[data-testid="stats-executive-kpi-comparison-period"]')->text();
    }
}
