<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Twig;

use App\Statistics\Benchmarking\Application\DTO\BenchmarkDistribution;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkDistributionBucket;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkMetricKey;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Translation\LocaleSwitcher;
use Twig\Environment;

final class DistributionCompareTemplateTest extends KernelTestCase
{
    protected function tearDown(): void
    {
        self::getContainer()->get(LocaleSwitcher::class)->reset();
        parent::tearDown();
    }

    public function testSideWithoutCasesIsNotApplicableAndHasAnEmptyBar(): void
    {
        // #1788: side A has no cases (no share), side B has 4 of 10 = 40 %.
        $distribution = new BenchmarkDistribution(BenchmarkMetricKey::Gender, [
            new BenchmarkDistributionBucket('female', 'Female', 0, 4, null, 40.0, null),
        ]);

        $crawler = $this->render('en', $distribution);

        self::assertSame(
            ['n/a', 'not applicable', 'width: 0%', 'width: 40%'],
            [
                $crawler->filter('.text-secondary [aria-hidden="true"]')->text(),
                $crawler->filter('.text-secondary .visually-hidden')->text(),
                $crawler->filter('.progress-bar')->eq(0)->attr('style'),
                $crawler->filter('.progress-bar')->eq(1)->attr('style'),
            ],
        );
    }

    public function testBothSharesUseTheSameGermanFormat(): void
    {
        // #3065: 2 of 10 = 20 % on side A, 1 of 5000 = 0.02 % on side B.
        $crawler = $this->render('de', new BenchmarkDistribution(BenchmarkMetricKey::Gender, [
            new BenchmarkDistributionBucket('female', 'Female', 2, 1, 20.0, 0.02, 1000.0),
        ]));

        self::assertSame("20,0\u{00A0}% / <\u{00A0}0,1\u{00A0}%", trim($crawler->filter('.text-secondary')->text(null, false)));
    }

    public function testAHiddenSideShowsItsTextAndNoOtherState(): void
    {
        // Side A is hidden (#1858), side B has no cases.
        $crawler = $this->render('en', new BenchmarkDistribution(BenchmarkMetricKey::Gender, [
            new BenchmarkDistributionBucket('female', 'Female', 0, 0, 0.0, null, null, 'hidden'),
        ]));

        self::assertStringStartsWith('hidden / n/a', trim($crawler->filter('.text-secondary')->text()));
    }

    private function render(string $locale, BenchmarkDistribution $distribution): Crawler
    {
        self::getContainer()->get(LocaleSwitcher::class)->setLocale($locale);

        return new Crawler(self::getContainer()->get(Environment::class)->render('@Statistics/benchmarking/_distribution_compare.html.twig', ['distribution' => $distribution]));
    }
}
