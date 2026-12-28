<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Translation;

use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\Insights\HospitalInsightSelector;
use App\Statistics\Application\Overview\OverviewComparisonKind;
use App\Statistics\Application\Overview\OverviewComparisonPeriod;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkDistribution;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkDistributionBucket;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkMetric;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkMetricFormat;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkMetricKey;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The sentences read correctly for every period, because the periods stand in brackets (#3376).
 */
final class HospitalInsightSentenceTest extends KernelTestCase
{
    #[DataProvider('provideTheOverviewNamesTheComparisonPeriodCases')]
    public function testTheOverviewNamesTheComparisonPeriod(OverviewComparisonKind $kind, string $german, string $english): void
    {
        $bounds = new StatisticsPeriodBounds(null);
        $key = new OverviewComparisonPeriod($bounds, $bounds, $kind)->shortLabelKey();
        $translator = self::getContainer()->get(TranslatorInterface::class);

        self::assertSame(
            "7,9\u{A0}% (November 2026) gegenüber 7,1\u{A0}% ({$german}): +0,8 %-Punkte.",
            $this->sentences('de', $translator->trans($key, [], 'statistics', 'de'))[0],
        );
        self::assertSame(
            "7.9% (November 2026) compared with 7.1% ({$english}): +0.8 pp.",
            $this->sentences('en', $translator->trans($key, [], 'statistics', 'en'))[0],
        );
    }

    /**
     * @return iterable<string, array{OverviewComparisonKind, string, string}>
     */
    public static function provideTheOverviewNamesTheComparisonPeriodCases(): iterable
    {
        yield 'month' => [OverviewComparisonKind::Month, 'Vormonat', 'previous month'];
        yield 'quarter' => [OverviewComparisonKind::Quarter, 'Vorquartal', 'previous quarter'];
        yield 'year' => [OverviewComparisonKind::Year, 'Vorjahr', 'previous year'];
        yield 'last 12 months' => [OverviewComparisonKind::Last12Months, '12 Monate davor', '12 months before'];
        yield 'running month' => [OverviewComparisonKind::MonthToDate, 'dieselben Tage im Vormonat', 'same days of the previous month'];
        yield 'running quarter' => [OverviewComparisonKind::QuarterToDate, 'derselbe Zeitraum im Vorquartal', 'same part of the previous quarter'];
        yield 'running year' => [OverviewComparisonKind::YearToDate, 'derselbe Zeitraum im Vorjahr', 'same part of the previous year'];
    }

    public function testAnIndicationIsNamedBeforeItsShares(): void
    {
        self::assertSame("Kopfverletzung: 4,5\u{A0}% (November 2026) gegenüber 6,0\u{A0}% (Vormonat): -1,5 %-Punkte.", $this->sentences('de', 'Vormonat')[1]);
        self::assertSame('Kopfverletzung: 4.5% (November 2026) compared with 6.0% (previous month): -1.5 pp.', $this->sentences('en', 'previous month')[1]);
    }

    /**
     * @return list<string>
     */
    private function sentences(string $locale, string $baseline): array
    {
        $insights = self::getContainer()->get(HospitalInsightSelector::class)->select(
            null,
            null,
            [new BenchmarkMetric(BenchmarkMetricKey::WithPhysician, 7.9, 7.1, 0.8, 11.3, 1.11, BenchmarkMetricFormat::Percent, 79, 1000, 71, 1000)],
            new BenchmarkDistribution(BenchmarkMetricKey::IndicationMix, [
                new BenchmarkDistributionBucket('a', 'Kopfverletzung', 45, 60, 4.5, 6.0, 0.75),
            ]),
            null,
            'https://example.test/stats',
            $baseline,
            'November 2026',
            $locale,
        );

        return array_column($insights, 'body');
    }
}
