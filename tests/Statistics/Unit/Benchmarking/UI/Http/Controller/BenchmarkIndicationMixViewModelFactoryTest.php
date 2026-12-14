<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\Benchmarking\UI\Http\Controller;

use App\Statistics\Benchmarking\Application\DTO\BenchmarkDistribution;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkDistributionBucket;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkMetricKey;
use App\Statistics\Benchmarking\UI\Http\Controller\BenchmarkIndicationMixRowViewModel;
use App\Statistics\Benchmarking\UI\Http\Controller\BenchmarkIndicationMixViewModel;
use App\Statistics\Benchmarking\UI\Http\Controller\BenchmarkIndicationMixViewModelFactory;
use App\Statistics\UI\Http\Navigation\StatisticsNavigationUrlBuilder;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Over-represented from a ratio of 1.1, under-represented up to 0.9; five rows per side are shown before "more".
 */
final class BenchmarkIndicationMixViewModelFactoryTest extends TestCase
{
    public function testTheRatioDecidesTheSideWithTheLimitsIncluded(): void
    {
        $viewModel = $this->create([
            $this->bucket('1', 2.0),
            $this->bucket('2', 1.1),
            $this->bucket('3', 1.09),
            $this->bucket('4', 1.0),
            $this->bucket('5', 0.91),
            $this->bucket('6', 0.9),
            $this->bucket('7', 0.25),
        ]);

        self::assertSame(['1', '2'], $this->keys($viewModel->overRepresented));
        self::assertSame(['6', '7'], $this->keys($viewModel->underRepresented));
    }

    public function testABucketWithoutRatioIsOnNeitherSide(): void
    {
        // Comparison share 0 %: no ratio (#1252). With `null <= 0.9` being true in PHP, it would have been listed
        // as under-represented.
        $viewModel = $this->create([$this->bucket('9', null)]);

        self::assertTrue($viewModel->isEmpty());
    }

    public function testOnlyNumericKeysLinkToTheIndicationInsightsWithTheCurrentQuery(): void
    {
        $viewModel = $this->create(
            [$this->bucket('42', 2.0), $this->bucket('invalid', 2.0)],
            new Request(query: ['scope' => 'public', 'period' => 'last_12_months']),
        );

        self::assertSame(
            'app_stats_insights_show?scope=public&period=last_12_months&dimension=indications&id=42',
            $viewModel->overRepresented[0]->insightsUrl,
        );
        self::assertNull($viewModel->overRepresented[1]->insightsUrl);
    }

    public function testASideCanExpandFromTheSixthRow(): void
    {
        $over = array_map(fn (int $index): BenchmarkDistributionBucket => $this->bucket('o'.$index, 2.0), range(1, 6));
        $under = array_map(fn (int $index): BenchmarkDistributionBucket => $this->bucket('u'.$index, 0.5), range(1, 5));

        $viewModel = $this->create([...$over, ...$under]);

        self::assertCount(6, $viewModel->overRepresented);
        self::assertTrue($viewModel->canExpandOver());
        self::assertCount(5, $viewModel->underRepresented);
        self::assertFalse($viewModel->canExpandUnder());
    }

    public function testNoBucketsGiveAnEmptyViewModel(): void
    {
        self::assertTrue($this->create([])->isEmpty());
    }

    /**
     * @param list<BenchmarkDistributionBucket> $buckets
     */
    private function create(array $buckets, Request $request = new Request()): BenchmarkIndicationMixViewModel
    {
        $router = $this->createStub(UrlGeneratorInterface::class);
        $router->method('generate')->willReturnCallback(
            static fn (string $route, array $params): string => $route.'?'.http_build_query($params),
        );

        return new BenchmarkIndicationMixViewModelFactory(new StatisticsNavigationUrlBuilder($router))
            ->create($request, new BenchmarkDistribution(BenchmarkMetricKey::IndicationMix, $buckets));
    }

    private function bucket(string $key, ?float $ratio): BenchmarkDistributionBucket
    {
        return new BenchmarkDistributionBucket($key, 'Indication '.$key, 10, 20, 10.0, 10.0, $ratio);
    }

    /**
     * @param list<BenchmarkIndicationMixRowViewModel> $rows
     *
     * @return list<string>
     */
    private function keys(array $rows): array
    {
        return array_map(static fn (BenchmarkIndicationMixRowViewModel $row): string => $row->bucket->key, $rows);
    }
}
