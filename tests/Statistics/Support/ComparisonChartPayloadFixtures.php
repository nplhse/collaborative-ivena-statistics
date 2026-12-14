<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Support;

use App\Statistics\Benchmarking\Application\DTO\BenchmarkDistribution;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkDistributionBucket;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkHeatmapData;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkMetricKey;
use Symfony\Component\Translation\Loader\ArrayLoader;
use Symfony\Component\Translation\Translator;

/**
 * Inputs and expected chart payloads shared by the benchmark and the insight compare chart payload factories, which
 * build the same distribution and heatmap payloads.
 */
final class ComparisonChartPayloadFixtures
{
    public static function translator(): Translator
    {
        $translator = new Translator('de');
        $translator->addLoader('array', new ArrayLoader());
        $translator->addResource('array', ['stats.age.young' => 'Jung (statistics)'], 'de', 'statistics');
        $translator->addResource('array', ['label.unknown' => 'Unbekannt (messages)'], 'de', 'messages');

        return $translator;
    }

    /**
     * Four buckets: a regular one, one with a hidden primary side, one whose comparison side has no cases, and one
     * with a plain label that is not a translation key.
     */
    public static function distribution(BenchmarkMetricKey $dimension): BenchmarkDistribution
    {
        return new BenchmarkDistribution($dimension, [
            new BenchmarkDistributionBucket('young', 'stats.age.young', 1, 3, 33.333, 50.0, 0.67),
            new BenchmarkDistributionBucket('unknown', 'label.unknown', 1, 3, 33.333, 50.0, null, primarySuppressionLabel: '< 3'),
            new BenchmarkDistributionBucket('plain', 'Plain label', 1, 0, 33.333, null, null),
            new BenchmarkDistributionBucket('other', 'Other', 0, 0, 0.0, 0.0, null, comparisonSuppressionLabel: '< 3'),
        ]);
    }

    /**
     * @return array{labels: list<string>, primary: list<float|null>, comparison: list<float|null>, primarySuppressed: list<string|null>, comparisonSuppressed: list<string|null>}
     */
    public static function expectedDistributionPayload(): array
    {
        return [
            // stats.* and statistics.* keys come from the statistics domain, field.* and label.* from messages.
            'labels' => ['Jung (statistics)', 'Unbekannt (messages)', 'Plain label', 'Other'],
            // Shares are rounded to one decimal; a hidden side and a side without cases have no bar.
            'primary' => [33.3, null, 33.3, 0.0],
            'comparison' => [50.0, 50.0, null, null],
            'primarySuppressed' => [null, '< 3', null, null],
            'comparisonSuppressed' => [null, null, null, '< 3'],
        ];
    }

    public static function heatmap(string $prefix): BenchmarkHeatmapData
    {
        return new BenchmarkHeatmapData(
            [$prefix.' Mon', $prefix.' Tue'],
            ['Night', 'Day'],
            [[1.5, null], [-2.0, 0.0]],
            [[10.0, null], [20.0, 30.0]],
            [[8.5, null], [22.0, 30.0]],
            2.0,
            [[null, '< 3'], [null, null]],
            [[null, null], [null, null]],
        );
    }

    /**
     * @return array<string, mixed>
     */
    public static function expectedHeatmapPayload(string $prefix): array
    {
        return [
            'rowLabels' => [$prefix.' Mon', $prefix.' Tue'],
            'columnLabels' => ['Night', 'Day'],
            'matrix' => [[1.5, null], [-2.0, 0.0]],
            'primaryShares' => [[10.0, null], [20.0, 30.0]],
            'comparisonShares' => [[8.5, null], [22.0, 30.0]],
            'maxAbsDelta' => 2.0,
            'primarySuppressedLabels' => [[null, '< 3'], [null, null]],
            'comparisonSuppressedLabels' => [[null, null], [null, null]],
        ];
    }
}
