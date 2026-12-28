<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Twig;

use App\Statistics\Benchmarking\Application\DTO\BenchmarkMetric;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkMetricFormat;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkMetricKey;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Translation\LocaleSwitcher;
use Twig\Environment;

final class KpiCompareTilesTest extends KernelTestCase
{
    protected function tearDown(): void
    {
        if (self::$booted) {
            self::getContainer()->get(LocaleSwitcher::class)->reset();
        }

        parent::tearDown();
    }

    public function testShareDeltaIsLabelledAsPercentagePoints(): void
    {
        // 25% vs. 20% (a KPI tile drops a zero decimal, #2998): 5.0 percentage points apart, a relative change of +25%.
        $html = $this->render('en', [$this->physicianShare()]);

        self::assertStringContainsString('>25%<', $html);
        self::assertStringContainsString('>20%<', $html);
        self::assertMatchesRegularExpression('/\+5.0\s+<span title="percentage points \(difference between two shares\)">/', $html);
        self::assertStringContainsString('<span aria-hidden="true">pp</span>', $html);
        self::assertStringContainsString('<span class="visually-hidden">percentage points (difference between two shares)</span>', $html);
        self::assertStringNotContainsString('+5.0%', $html);
    }

    public function testShareDeltaUsesGermanUnit(): void
    {
        $html = $this->render('de', [$this->physicianShare()]);

        // German separators (#2003, #2998): 25 % vs. 20 % with a non-breaking space and no zero decimal, +5,0 percentage points, ratio 1,3 (1.25 rounded half up).
        self::assertStringContainsString("25\u{00A0}%", $html);
        self::assertStringContainsString("20\u{00A0}%", $html);
        self::assertMatchesRegularExpression('/\+5,0\s+<span title="Prozentpunkte/', $html);
        self::assertStringContainsString('1,3×', $html);
        self::assertStringContainsString('<span aria-hidden="true">%-Punkte</span>', $html);
        self::assertStringContainsString('title="Prozentpunkte (Differenz zweier Anteile)"', $html);
    }

    public function testCountDeltaHasNoPercentagePointUnit(): void
    {
        $html = $this->render('en', [
            new BenchmarkMetric(BenchmarkMetricKey::Total, 120.0, 100.0, 20.0, 20.0, 1.2, BenchmarkMetricFormat::Count),
        ]);

        self::assertStringContainsString('+20', $html);
        self::assertStringNotContainsString('percentage points', $html);
    }

    public function testUndefinedRatioIsShownAsNotAvailable(): void
    {
        // 5 vs. 0 cases: the ratio 5 / 0 is undefined; the builder stores null (#1252).
        $html = $this->render('en', [
            new BenchmarkMetric(BenchmarkMetricKey::Total, 5.0, 0.0, 5.0, null, null, BenchmarkMetricFormat::Count),
        ]);

        self::assertStringContainsString('data-testid="test-total-ratio-unavailable"', $html);
        self::assertStringContainsString('<span aria-hidden="true">n/a</span>', $html);
        self::assertStringContainsString('<span class="visually-hidden">Ratio not computable: the comparison value is 0</span>', $html);
        self::assertStringNotContainsString('0.0×', $html);
        self::assertStringContainsString('+5', $html);
    }

    public function testUndefinedRatioUsesGermanText(): void
    {
        $html = $this->render('de', [
            new BenchmarkMetric(BenchmarkMetricKey::Total, 5.0, 0.0, 5.0, null, null, BenchmarkMetricFormat::Count),
        ]);

        self::assertStringContainsString('title="Verhältnis nicht berechenbar: Vergleichswert ist 0"', $html);
    }

    /**
     * @return iterable<string, array{string, bool, string}>
     */
    public static function sidesWithoutValue(): iterable
    {
        yield 'no cases, English' => ['en', false, 'A: no cases'];
        yield 'no cases, German' => ['de', false, 'A: keine Fälle'];
        yield 'cases without an age, English' => ['en', true, 'A: not available'];
        yield 'cases without an age, German' => ['de', true, 'A: nicht verfügbar'];
    }

    #[DataProvider('sidesWithoutValue')]
    public function testASideWithoutValueIsTheReasonForNoComparison(string $locale, bool $missing, string $reason): void
    {
        // #1788, #2996, #3091: side A has no median age, side B has 40. Only the 40 is shown as a value.
        $tile = $this->tile($locale, new BenchmarkMetric(BenchmarkMetricKey::MedianAge, null, 40.0, null, null, null, BenchmarkMetricFormat::Years, primaryMissing: $missing));

        self::assertSame([$reason], $this->reasons($tile));
        self::assertSame(['B'], $tile->filter('.badge')->each(static fn (Crawler $badge): string => $badge->text()));
        self::assertStringContainsString('40', $tile->filter('.mt-auto')->text());
        self::assertStringNotContainsString('ratio-unavailable', $tile->html());
    }

    public function testAHiddenSideIsTheReasonForNoComparison(): void
    {
        // #2996: a hidden median has no value either, but only the hidden text may appear.
        $tile = $this->tile('en', new BenchmarkMetric(BenchmarkMetricKey::MedianAge, 40.0, null, null, null, null, BenchmarkMetricFormat::Years, comparisonSuppressionLabel: '< 3 hospitals'));

        self::assertStringContainsString('No comparison possible', $tile->text());
        self::assertSame(['B: < 3 hospitals'], $this->reasons($tile));
        self::assertSame(['A'], $tile->filter('.badge')->each(static fn (Crawler $badge): string => $badge->text()));
        self::assertStringNotContainsString('no cases', $tile->text());
    }

    public function testTwoHiddenSidesShowBothReasonsAndNoValue(): void
    {
        $tile = $this->tile('en', new BenchmarkMetric(BenchmarkMetricKey::MedianAge, null, null, null, null, null, BenchmarkMetricFormat::Years, primarySuppressionLabel: '< 10', comparisonSuppressionLabel: 'hidden'));

        self::assertSame(['A: < 10', 'B: hidden'], $this->reasons($tile));
        self::assertCount(0, $tile->filter('.badge'));
    }

    public function testTooFewCasesShowBothValuesAndNoDifference(): void
    {
        // 25% vs. 20%, but one side has fewer cases than a ratio needs.
        $tile = new Crawler($this->render('en', [$this->physicianShare()], suppressRatios: true))->filter('[data-testid="test-with_physician"]');

        self::assertSame(['Too few cases'], $this->reasons($tile));
        self::assertSame(['A', 'B'], $tile->filter('.badge')->each(static fn (Crawler $badge): string => $badge->text()));
        self::assertStringNotContainsString('+5.0', $tile->text());
    }

    public function testDefinedRatioIsShown(): void
    {
        // 120 vs. 100 cases: ratio 1.2.
        $html = $this->render('en', [
            new BenchmarkMetric(BenchmarkMetricKey::Total, 120.0, 100.0, 20.0, 20.0, 1.2, BenchmarkMetricFormat::Count),
        ]);

        self::assertStringContainsString('1.2×', $html);
        self::assertStringNotContainsString('ratio-unavailable', $html);
    }

    /**
     * Same digits in both languages, only the separators change (#2003): 1234 vs. 1000 cases is +234, ratio 1.234 → 1.2.
     */
    public function testCountsUseTheReadersThousandsSeparator(): void
    {
        $metric = new BenchmarkMetric(BenchmarkMetricKey::Total, 1234.0, 1000.0, 234.0, 23.4, 1.234, BenchmarkMetricFormat::Count);

        $english = new Crawler($this->render('en', [$metric]))->filter('[data-testid="test-total"]');
        $german = new Crawler($this->render('de', [$metric]))->filter('[data-testid="test-total"]');

        foreach (['1,234', '1,000', '+234'] as $englishValue) {
            self::assertStringContainsString($englishValue, $english->text());
        }
        foreach (['1.234', '1.000', '+234'] as $germanValue) {
            self::assertStringContainsString($germanValue, $german->text());
        }
        self::assertStringContainsString('1.2×', $english->html());
        self::assertStringContainsString('1,2×', $german->html());
    }

    /**
     * A difference that rounds to zero from below stays "0.0", as before; format_number alone would print "-0.0".
     */
    public function testANegativeDifferenceThatRoundsToZeroHasNoMinusSign(): void
    {
        // Physician share 19.96% vs. 20.0%: -0.04 pp, shown as 0.0.
        $metric = new BenchmarkMetric(BenchmarkMetricKey::WithPhysician, 19.96, 20.0, -0.04, -0.2, 0.998, BenchmarkMetricFormat::Percent);

        $english = new Crawler($this->render('en', [$metric]))->filter('[data-testid="test-with_physician"] .h2');
        $german = new Crawler($this->render('de', [$metric]))->filter('[data-testid="test-with_physician"] .h2');

        self::assertMatchesRegularExpression('/^0\.0\s/', trim($english->text()));
        self::assertMatchesRegularExpression('/^0,0\s/', trim($german->text()));
    }

    /**
     * @return iterable<string, array{BenchmarkMetric, string, string}>
     */
    public static function assessedMetrics(): iterable
    {
        // Mean transport time 30 vs. 25 min: no rating, neutral.
        yield 'longer transport' => [new BenchmarkMetric(BenchmarkMetricKey::MeanTransport, 30.0, 25.0, 5.0, 20.0, 1.2, BenchmarkMetricFormat::Minutes), 'text-secondary', 'bg-secondary-lt'];
        // Physician share 25,0 % vs. 20,0 %: +5,0 pp, ratio 1,25 — more is favourable.
        yield 'more physician' => [new BenchmarkMetric(BenchmarkMetricKey::WithPhysician, 25.0, 20.0, 5.0, 25.0, 1.25, BenchmarkMetricFormat::Percent), 'text-success', 'bg-green-lt'];
        // Cath lab share 4,0 % vs. 6,0 %: -2,0 pp, ratio 0,67 — less is unfavourable.
        yield 'less cath lab' => [new BenchmarkMetric(BenchmarkMetricKey::Cathlab, 4.0, 6.0, -2.0, -33.3, 0.67, BenchmarkMetricFormat::Percent), 'text-danger', 'bg-red-lt'];
        // Resuscitation room share 6,0 % vs. 4,0 %: +2,0 pp, ratio 1,5 — more is favourable.
        yield 'more resus' => [new BenchmarkMetric(BenchmarkMetricKey::Resus, 6.0, 4.0, 2.0, 50.0, 1.5, BenchmarkMetricFormat::Percent), 'text-success', 'bg-green-lt'];
        // Median age 70 vs. 65 years: case mix, neutral.
        yield 'older patients' => [new BenchmarkMetric(BenchmarkMetricKey::MedianAge, 70.0, 65.0, 5.0, 7.7, 1.08, BenchmarkMetricFormat::Years), 'text-secondary', 'bg-secondary-lt'];
        // 120 vs. 100 allocations: volume, neutral.
        yield 'more allocations' => [new BenchmarkMetric(BenchmarkMetricKey::Total, 120.0, 100.0, 20.0, 20.0, 1.2, BenchmarkMetricFormat::Count), 'text-secondary', 'bg-secondary-lt'];
        // Weekend share 30,0 % vs. 28,0 %: neutral.
        yield 'more weekend' => [new BenchmarkMetric(BenchmarkMetricKey::Weekend, 30.0, 28.0, 2.0, 7.1, 1.07, BenchmarkMetricFormat::Percent), 'text-secondary', 'bg-secondary-lt'];
        // Physician share 20,04 % vs. 20,0 %: shown as +0,0 pp, so no change.
        yield 'physician rounds to zero' => [new BenchmarkMetric(BenchmarkMetricKey::WithPhysician, 20.04, 20.0, 0.04, 0.2, 1.002, BenchmarkMetricFormat::Percent), 'text-secondary', 'bg-secondary-lt'];
    }

    #[DataProvider('assessedMetrics')]
    public function testColourFollowsTheMeaningOfTheMetric(BenchmarkMetric $metric, string $textClass, string $badgeClass): void
    {
        $tile = new Crawler($this->render('en', [$metric]))->filter('[data-testid="test-'.$metric->key->value.'"]');

        $delta = (string) $tile->filter('.h2')->attr('class');
        self::assertStringContainsString($textClass, $delta);
        foreach (['text-success', 'text-danger', 'text-secondary'] as $other) {
            if ($other !== $textClass) {
                self::assertStringNotContainsString($other, $delta);
            }
        }
        self::assertStringContainsString($badgeClass, (string) $tile->filter('.h2 + .badge')->attr('class'));
    }

    public function testTheVolumeIsRatedAgainstAnEarlierPeriodOfTheSameScope(): void
    {
        // 5.0 vs. 4.0 cases per day: +1.0.
        $tiles = new Crawler($this->render('en', [
            new BenchmarkMetric(BenchmarkMetricKey::CasesPerDay, 5.0, 4.0, 1.0, 25.0, 1.25, BenchmarkMetricFormat::Decimal),
        ], rateVolume: true));

        self::assertStringContainsString('text-success', (string) $tiles->filter('[data-testid="test-cases_per_day"] .h2')->attr('class'));
    }

    private function physicianShare(): BenchmarkMetric
    {
        return new BenchmarkMetric(BenchmarkMetricKey::WithPhysician, 25.0, 20.0, 5.0, 25.0, 1.25, BenchmarkMetricFormat::Percent);
    }

    public function testAMedianShowsTheNumberOfItsValues(): void
    {
        // Median age 71 from 37 values against 62 from 1 value (#2869).
        $html = $this->render('de', [
            new BenchmarkMetric(BenchmarkMetricKey::MedianAge, 71.0, 62.0, 9.0, 14.5, 1.15, BenchmarkMetricFormat::Years, primaryObservations: 37, comparisonObservations: 1),
        ]);
        $crawler = new Crawler($html);

        self::assertSame('· aus 37 Werten', trim($crawler->filter('[data-testid="test-median_age-primary-observations"]')->text()));
        self::assertSame('· aus 1 Wert', trim($crawler->filter('[data-testid="test-median_age-comparison-observations"]')->text()));
    }

    public function testAHiddenMedianShowsTheValuesTextAndNoNumberOfValues(): void
    {
        $html = $this->render('en', [
            new BenchmarkMetric(BenchmarkMetricKey::MedianAge, null, 62.0, null, null, null, BenchmarkMetricFormat::Years, primarySuppressionLabel: '< 10 values', comparisonObservations: 37),
        ]);
        $crawler = new Crawler($html);

        self::assertStringContainsString('&lt; 10 values', $html);
        self::assertCount(0, $crawler->filter('[data-testid="test-median_age-primary-observations"]'));
        self::assertSame('· from 37 values', trim($crawler->filter('[data-testid="test-median_age-comparison-observations"]')->text()));
    }

    private function tile(string $locale, BenchmarkMetric $metric): Crawler
    {
        return new Crawler($this->render($locale, [$metric]))->filter(sprintf('[data-testid="test-%s"]', $metric->key->value));
    }

    /**
     * @return list<string>
     */
    private function reasons(Crawler $tile): array
    {
        return array_values($tile->filter('[data-testid$="-no-comparison"] .small')->each(static fn (Crawler $reason): string => $reason->text()));
    }

    /**
     * @param list<BenchmarkMetric> $metrics
     */
    private function render(string $locale, array $metrics, bool $suppressRatios = false, bool $rateVolume = false): string
    {
        self::bootKernel();
        // The switcher sets the translator and the PHP default locale, which format_number reads (#2003).
        self::getContainer()->get(LocaleSwitcher::class)->setLocale($locale);

        $twig = self::getContainer()->get(Environment::class);

        return $twig->render('@Statistics/_kpi_compare_tiles.html.twig', [
            'metrics' => $metrics,
            'metricLabelKeys' => [],
            'suppressRatios' => $suppressRatios,
            'rateVolume' => $rateVolume,
            'sideAShortKey' => 'stats.insights.compare.side_a_short',
            'sideBShortKey' => 'stats.insights.compare.side_b_short',
            'testIdPrefix' => 'test',
        ]);
    }
}
