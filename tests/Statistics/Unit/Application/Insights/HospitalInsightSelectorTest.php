<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\Application\Insights;

use App\Shared\Application\Locale\ShareFormatter;
use App\Statistics\Application\Insights\HospitalInsight;
use App\Statistics\Application\Insights\HospitalInsightSelector;
use App\Statistics\Application\Insights\HospitalInsightTrend;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkDistribution;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkMetric;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkMetricFormat;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkMetricKey;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

final class HospitalInsightSelectorTest extends TestCase
{
    public function testPhysicianInsightUsesBaselineDeltaInPercentagePoints(): void
    {
        $selector = $this->selector();

        $insights = $selector->select(
            null,
            null,
            [
                new BenchmarkMetric(
                    BenchmarkMetricKey::WithPhysician,
                    15.9,
                    13.4,
                    2.5,
                    18.7,
                    1.19,
                    BenchmarkMetricFormat::Percent,
                    159,
                    1000,
                    134,
                    1000,
                ),
            ],
            new BenchmarkDistribution(BenchmarkMetricKey::IndicationMix, []),
            null,
            'https://example.test/stats',
            'your last 12 months',
            'May 2026',
        );

        self::assertCount(1, $insights);
        self::assertSame('monthly_reminder.insight.physician.title', $insights[0]->title);
        self::assertStringContainsString('15.9', $insights[0]->body);
        self::assertStringContainsString('13.4', $insights[0]->body);
        self::assertStringContainsString('delta_pp=+2.5 monthly_reminder.unit.percentage_points', $insights[0]->body);
        self::assertStringNotContainsString('+2.5%', $insights[0]->body);
        self::assertSame('https://example.test/stats', $insights[0]->linkUrl);
    }

    /**
     * #1242: a German reader gets decimal commas: 15.9 % against 13.4 %, +2.5 points, volume +12.3 %.
     */
    public function testGermanInsightsUseDecimalCommas(): void
    {
        $selector = $this->selector();

        $insights = $selector->select(
            12.25,
            null,
            [
                new BenchmarkMetric(
                    BenchmarkMetricKey::WithPhysician,
                    15.9,
                    13.4,
                    2.5,
                    18.7,
                    1.19,
                    BenchmarkMetricFormat::Percent,
                    159,
                    1000,
                    134,
                    1000,
                ),
            ],
            new BenchmarkDistribution(BenchmarkMetricKey::IndicationMix, []),
            null,
            'https://example.test/stats',
            'Ihre letzten 12 Monate',
            'Mai 2026',
            'de',
        );

        self::assertCount(2, $insights);
        self::assertStringContainsString("percent=+12,3\u{00A0}%", $insights[0]->body);
        self::assertStringContainsString("primary_percent=15,9\u{00A0}%", $insights[1]->body);
        self::assertStringContainsString("baseline_percent=13,4\u{00A0}%", $insights[1]->body);
        self::assertStringContainsString('delta_pp=+2,5 monthly_reminder.unit.percentage_points', $insights[1]->body);
    }

    public function testMetricInsideBaselineBandProducesNoInsight(): void
    {
        $selector = $this->selector();

        $insights = $selector->select(
            null,
            null,
            [
                new BenchmarkMetric(
                    BenchmarkMetricKey::WithPhysician,
                    14.0,
                    13.4,
                    0.6,
                    4.5,
                    1.04,
                    BenchmarkMetricFormat::Percent,
                ),
            ],
            new BenchmarkDistribution(BenchmarkMetricKey::IndicationMix, []),
            null,
            'https://example.test/stats',
            'your last 12 months',
            'May 2026',
        );

        self::assertSame([], $insights);
    }

    public function testZeroAgainstZeroBaselineProducesNoInsight(): void
    {
        // 0 of 100 (0 %) against 0 of 100 (0 %): no ratio and no change (#1252). The undefined ratio used to be 0.0,
        // outside the 0.9–1.1 band, and produced a hint "0.0 % against 0.0 %".
        $insights = $this->selectFor(new BenchmarkMetric(BenchmarkMetricKey::Cpr, 0.0, 0.0, 0.0, null, null, BenchmarkMetricFormat::Percent, 0, 100, 0, 100));

        self::assertSame([], $insights);
    }

    public function testPositiveValueAgainstZeroBaselineProducesARisingInsight(): void
    {
        // 3 of 100 (3.0 %) against 0 of 100 (0 %): no ratio, but a rise of 3.0 percentage points (#1252).
        $insights = $this->selectFor(new BenchmarkMetric(BenchmarkMetricKey::Cpr, 3.0, 0.0, 3.0, null, null, BenchmarkMetricFormat::Percent, 3, 100, 0, 100));

        self::assertCount(1, $insights);
        self::assertSame('monthly_reminder.insight.cpr.title', $insights[0]->title);
        self::assertStringContainsString('baseline_percent=0.0', $insights[0]->body);
        self::assertStringContainsString('delta_pp=+3.0', $insights[0]->body);
        self::assertSame(HospitalInsightTrend::Up, $insights[0]->trend);
    }

    public function testBaselinePeriodWithoutCasesProducesNoInsight(): void
    {
        // 3 of 100 (3.0 %) against a baseline month without any case: the baseline has no rate, so there is nothing
        // to compare with (#1252, #1788). It used to read "3.0 % against 0.0 %".
        $insights = $this->selectFor(new BenchmarkMetric(BenchmarkMetricKey::Cpr, 3.0, 0.0, 3.0, null, null, BenchmarkMetricFormat::Percent, 3, 100, 0, 0));

        self::assertSame([], $insights);
    }

    #[DataProvider('provideRatingFollowsTheFigureCases')]
    public function testRatingFollowsTheFigure(BenchmarkMetricKey $key, float $value, ?bool $expected): void
    {
        // Against 20 % in the comparison period.
        $insights = $this->selectFor(new BenchmarkMetric($key, $value, 20.0, $value - 20.0, null, $value / 20.0, BenchmarkMetricFormat::Percent, (int) $value, 100, 20, 100));

        self::assertCount(1, $insights);
        self::assertSame($expected, $insights[0]->favourable);
    }

    /**
     * @return iterable<string, array{BenchmarkMetricKey, float, ?bool}>
     */
    public static function provideRatingFollowsTheFigureCases(): iterable
    {
        yield 'more cases with a physician' => [BenchmarkMetricKey::WithPhysician, 30.0, true];
        yield 'fewer cases with a physician' => [BenchmarkMetricKey::WithPhysician, 10.0, false];
        yield 'more resuscitations: case mix, no rating' => [BenchmarkMetricKey::Cpr, 30.0, null];
    }

    public function testADifferenceShownAsZeroHasNoRating(): void
    {
        // 0.10 % against 0.06 %: the ratio of 1.67 produces an insight, but the difference is shown as +0.0.
        $insights = $this->selectFor(new BenchmarkMetric(BenchmarkMetricKey::Resus, 0.1, 0.06, 0.04, null, 1.67, BenchmarkMetricFormat::Percent, 1, 1000, 1, 1667));

        self::assertCount(1, $insights);
        self::assertNull($insights[0]->favourable);
    }

    public function testVolumeMomInsightIsSelectedWhenChangeIsSignificant(): void
    {
        $selector = $this->selector();

        $insights = $selector->select(
            8.5,
            null,
            [],
            new BenchmarkDistribution(BenchmarkMetricKey::IndicationMix, []),
            null,
            'https://example.test/stats',
            'your last 12 months',
            'May 2026',
        );

        self::assertCount(1, $insights);
        self::assertTrue($insights[0]->favourable);
        // The title names the comparison period: the previous month unless a reminder passes its unit (#2101).
        self::assertSame('monthly_reminder.insight.volume_mom.title [unit=month]', $insights[0]->title);
    }

    public function testAQuarterlyReminderNamesTheQuarterInTheVolumeInsight(): void
    {
        $selector = $this->selector();

        $insights = $selector->select(
            8.5,
            null,
            [],
            new BenchmarkDistribution(BenchmarkMetricKey::IndicationMix, []),
            null,
            'https://example.test/stats',
            'your last 12 months',
            '2nd quarter 2026',
            periodUnit: 'quarter',
        );

        self::assertSame('monthly_reminder.insight.volume_mom.title [unit=quarter]', $insights[0]->title);
        self::assertStringContainsString('unit=quarter', $insights[0]->body);
    }

    public function testVolumeYoyInsightTakesPriorityOverMom(): void
    {
        $selector = $this->selector();

        $insights = $selector->select(
            12.0,
            -6.0,
            [],
            new BenchmarkDistribution(BenchmarkMetricKey::IndicationMix, []),
            null,
            'https://example.test/stats',
            'your last 12 months',
            'May 2026',
        );

        self::assertCount(1, $insights);
        self::assertSame('monthly_reminder.insight.volume_yoy.title', $insights[0]->title);
        // 6 % fewer allocations than a year before.
        self::assertFalse($insights[0]->favourable);
    }

    public function testQualityInsightWhenRejectionRateImproves(): void
    {
        $selector = $this->selector();

        $insights = $selector->select(
            null,
            null,
            [],
            new BenchmarkDistribution(BenchmarkMetricKey::IndicationMix, []),
            -2.4,
            'https://example.test/stats',
            'your last 12 months',
            'May 2026',
        );

        self::assertCount(1, $insights);
        self::assertSame('monthly_reminder.insight.quality.title', $insights[0]->title);
        self::assertNull($insights[0]->note);
        self::assertTrue($insights[0]->favourable);
    }

    public function testQualityInsightCarriesTheRejectionRateNote(): void
    {
        $selector = $this->selector();

        $insights = $selector->select(
            null,
            null,
            [],
            new BenchmarkDistribution(BenchmarkMetricKey::IndicationMix, []),
            -2.4,
            'https://example.test/stats',
            'your last 12 months',
            'May 2026',
            rejectionRateNote: 'Applies to all imported rows.',
        );

        self::assertCount(1, $insights);
        self::assertSame('Applies to all imported rows.', $insights[0]->note);
    }

    public function testResusInsightUsesBaselineComparison(): void
    {
        $selector = $this->selector();

        $insights = $selector->select(
            null,
            null,
            [
                new BenchmarkMetric(
                    BenchmarkMetricKey::Resus,
                    4.0,
                    2.0,
                    2.0,
                    100.0,
                    2.0,
                    BenchmarkMetricFormat::Percent,
                    4,
                    100,
                    2,
                    100,
                ),
            ],
            new BenchmarkDistribution(BenchmarkMetricKey::IndicationMix, []),
            null,
            'https://example.test/stats',
            'your last 12 months',
            'May 2026',
        );

        self::assertCount(1, $insights);
        self::assertSame('monthly_reminder.insight.resus.title', $insights[0]->title);
    }

    public function testIndicationInsightUsesLargestDeviationBucket(): void
    {
        $selector = $this->selector();

        $insights = $selector->select(
            null,
            null,
            [],
            new BenchmarkDistribution(BenchmarkMetricKey::IndicationMix, [
                new \App\Statistics\Benchmarking\Application\DTO\BenchmarkDistributionBucket(
                    'a',
                    'Chest pain',
                    10,
                    8,
                    12.0,
                    8.0,
                    1.5,
                ),
            ]),
            null,
            'https://example.test/stats',
            'your last 12 months',
            'May 2026',
        );

        self::assertCount(1, $insights);
        self::assertSame('monthly_reminder.insight.indication.title', $insights[0]->title);
        self::assertStringContainsString('Chest pain', $insights[0]->body);
    }

    public function testIndicationBucketWithoutShareIsSkipped(): void
    {
        // #1788: a bucket whose side has no cases has no share; it is no deviation (12 % vs. no value).
        $selector = $this->selector();

        $insights = $selector->select(
            null,
            null,
            [],
            new BenchmarkDistribution(BenchmarkMetricKey::IndicationMix, [
                new \App\Statistics\Benchmarking\Application\DTO\BenchmarkDistributionBucket('a', 'Chest pain', 10, 0, 12.0, null, null),
            ]),
            null,
            'https://example.test/stats',
            'your last 12 months',
            'May 2026',
        );

        self::assertSame([], $insights);
    }

    public function testSelectPassesExplicitLocaleToTranslator(): void
    {
        $capturedLocale = null;
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(
            static function (
                string $id,
                array $parameters = [],
                ?string $domain = null,
                ?string $locale = null,
            ) use (&$capturedLocale): string {
                $capturedLocale = $locale;

                return $id;
            },
        );

        new HospitalInsightSelector($translator, new ShareFormatter($translator))->select(
            10.0,
            null,
            [],
            new BenchmarkDistribution(BenchmarkMetricKey::IndicationMix, []),
            null,
            'https://example.test/stats',
            'your last 12 months',
            'May 2026',
            'de',
        );

        self::assertSame('de', $capturedLocale);
    }

    /**
     * @return list<HospitalInsight>
     */
    private function selectFor(BenchmarkMetric $metric): array
    {
        return $this->selector()->select(
            null,
            null,
            [$metric],
            new BenchmarkDistribution(BenchmarkMetricKey::IndicationMix, []),
            null,
            'https://example.test/stats',
            'your last 12 months',
            'May 2026',
        );
    }

    private function selector(): HospitalInsightSelector
    {
        $translator = $this->translator();

        return new HospitalInsightSelector($translator, new ShareFormatter($translator));
    }

    private function translator(): TranslatorInterface
    {
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(
            static function (string $id, array $parameters = []): string {
                if ([] === $parameters) {
                    return $id;
                }

                $parts = [];
                foreach ($parameters as $key => $value) {
                    $parts[] = sprintf('%s=%s', $key, $value);
                }

                return $id.' ['.implode(', ', $parts).']';
            },
        );
        $translator->method('getLocale')->willReturn('en');

        return $translator;
    }
}
