<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Twig;

use App\Statistics\Benchmarking\Application\DTO\BenchmarkDistribution;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkDistributionBucket;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkMetricKey;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Twig\Environment;

final class DistributionCompareTemplateTest extends KernelTestCase
{
    public function testSideWithoutCasesShowsADashAndAnEmptyBar(): void
    {
        // #1788: side A has no cases (no share), side B has 4 of 10 = 40 %.
        $distribution = new BenchmarkDistribution(BenchmarkMetricKey::Gender, [
            new BenchmarkDistributionBucket('female', 'Female', 0, 4, null, 40.0, null),
        ]);

        $twig = self::getContainer()->get('twig');
        self::assertInstanceOf(Environment::class, $twig);
        $crawler = new Crawler($twig->render('@Statistics/benchmarking/_distribution_compare.html.twig', ['distribution' => $distribution]));

        self::assertSame(
            ['— / 40,0%', 'width: 0%', 'width: 40%'],
            [
                trim($crawler->filter('.text-secondary')->first()->text()),
                $crawler->filter('.progress-bar')->eq(0)->attr('style'),
                $crawler->filter('.progress-bar')->eq(1)->attr('style'),
            ],
        );
    }
}
