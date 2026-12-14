<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\Application\InsightCompare;

use App\Statistics\Application\InsightCompare\DTO\InsightCompareInsight;
use App\Statistics\Application\InsightCompare\DTO\InsightCompareInsightSeverity;
use App\Statistics\Application\InsightCompare\InsightCompareInsightEngine;
use App\Statistics\Infrastructure\Query\InsightCompare\Dto\InsightCompareSideCounts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class InsightCompareInsightEngineTest extends TestCase
{
    private InsightCompareInsightEngine $engine;

    protected function setUp(): void
    {
        $this->engine = new InsightCompareInsightEngine();
    }

    public function testReturnsEmptyWhenSampleSizeTooSmall(): void
    {
        self::assertSame([], $this->engine->build(
            $this->sideCounts(total: 20),
            $this->sideCounts(total: 50),
        ));
    }

    public function testPhysicianNeutralInsightWhenRatesBalanced(): void
    {
        $ids = $this->insightIds($this->engine->build(
            $this->sideCounts(total: 100, withPhysician: 50),
            $this->sideCounts(total: 100, withPhysician: 50),
        ));

        self::assertContains('physician_neutral', $ids);
        self::assertNotContains('physician', $ids);
        self::assertLessThanOrEqual(2, \count($ids));
    }

    public function testPhysicianInsightWhenRatioHigh(): void
    {
        $insights = $this->engine->build(
            $this->sideCounts(total: 100, withPhysician: 81),
            $this->sideCounts(total: 100, withPhysician: 40),
        );

        self::assertNotEmpty($insights);
        self::assertSame('physician', $insights[0]->id);
        self::assertGreaterThanOrEqual(1.5, $insights[0]->ratio);
        self::assertSame(InsightCompareInsightSeverity::Critical, $insights[0]->severity);
    }

    /**
     * Severity of a rate insight by its ratio A/B (#2230: fixed data for each step instead of the random fixtures).
     * Physician is medically critical (critical from 2.0), weekend is not (critical from 2.5); both are elevated from 1.5.
     *
     * @return iterable<string, array{string, int, int, InsightCompareInsightSeverity}>
     */
    public static function severityByRatio(): iterable
    {
        yield 'physician 64 % vs. 40 %: ratio 1.6' => ['physician', 64, 40, InsightCompareInsightSeverity::Elevated];
        yield 'physician 80 % vs. 40 %: ratio 2.0' => ['physician', 80, 40, InsightCompareInsightSeverity::Critical];
        yield 'weekend 28 % vs. 20 %: ratio 1.4' => ['weekend', 28, 20, InsightCompareInsightSeverity::Neutral];
        yield 'weekend 40 % vs. 20 %: ratio 2.0' => ['weekend', 40, 20, InsightCompareInsightSeverity::Elevated];
        yield 'weekend 50 % vs. 20 %: ratio 2.5' => ['weekend', 50, 20, InsightCompareInsightSeverity::Critical];
    }

    #[DataProvider('severityByRatio')]
    public function testSeverityFollowsTheRatio(string $id, int $countA, int $countB, InsightCompareInsightSeverity $expected): void
    {
        $insights = $this->engine->build(
            $this->sideCounts(total: 100, withPhysician: 'physician' === $id ? $countA : 0, weekend: 'weekend' === $id ? $countA : 0),
            $this->sideCounts(total: 100, withPhysician: 'physician' === $id ? $countB : 0, weekend: 'weekend' === $id ? $countB : 0),
        );

        $byId = array_column(array_map(static fn (InsightCompareInsight $insight): array => [$insight->id, $insight], $insights), 1, 0);
        self::assertArrayHasKey($id, $byId);
        self::assertSame($expected, $byId[$id]->severity);
    }

    public function testDoesNotEmitLowDirectionRateInsights(): void
    {
        $ids = $this->insightIds($this->engine->build(
            $this->sideCounts(total: 100, withPhysician: 10),
            $this->sideCounts(total: 100, withPhysician: 40),
        ));

        self::assertNotContains('physician_low', $ids);
        self::assertNotContains('physician', $ids);
    }

    public function testOmitsDisabledInsightIdsFromBothSides(): void
    {
        $ids = $this->insightIds($this->engine->build(
            $this->sideCounts(total: 100, withPhysician: 81, infectious: 40),
            $this->sideCounts(total: 100, withPhysician: 40, infectious: 5),
            ['physician', 'infectious'],
        ));

        self::assertNotContains('physician', $ids);
        self::assertNotContains('infectious', $ids);
    }

    public function testSuppressesFloodingWhenIndicationAMuchLower(): void
    {
        $insights = $this->engine->build(
            $this->sideCounts(
                total: 100,
                withPhysician: 9,
                resus: 1,
                cathlab: 0,
                urgencyEmergency: 2,
                cpr: 0,
                ventilated: 0,
            ),
            $this->sideCounts(
                total: 100,
                withPhysician: 96,
                resus: 78,
                cathlab: 43,
                urgencyEmergency: 100,
                cpr: 94,
                ventilated: 97,
            ),
        );

        self::assertSame([], $insights);
    }

    public function testSuppressesMarginalRateDifferenceBelowThreePercentagePoints(): void
    {
        $ids = $this->insightIds($this->engine->build(
            $this->sideCounts(total: 100, resus: 13),
            $this->sideCounts(total: 100, resus: 10),
        ));

        self::assertNotContains('resus', $ids);
        self::assertNotContains('resus_low', $ids);
    }

    /**
     * Both cases have a resus ratio of 2.0, above the minimum ratio of 1.5. Only the rates 8 % and 4 % are at least
     * 3 percentage points apart; 2 % and 1 % are 1 point apart and give no insight.
     */
    #[DataProvider('highRatioRateGapProvider')]
    public function testHighRatioNeedsAtLeastThreePercentagePointsDifference(int $resusA, int $resusB, bool $expected): void
    {
        $ids = $this->insightIds($this->engine->build(
            $this->sideCounts(total: 100, resus: $resusA),
            $this->sideCounts(total: 100, resus: $resusB),
        ));

        self::assertSame($expected, \in_array('resus', $ids, true));
    }

    /**
     * @return iterable<string, array{int, int, bool}>
     */
    public static function highRatioRateGapProvider(): iterable
    {
        yield '2 % vs 1 %: 1 point' => [2, 1, false];
        yield '8 % vs 4 %: 4 points' => [8, 4, true];
    }

    public function testDoesNotFillSixInsightsForSimilarProfiles(): void
    {
        $insights = $this->engine->build(
            $this->sideCounts(
                total: 100,
                withPhysician: 50,
                resus: 20,
                cathlab: 10,
                urgencyEmergency: 30,
                nightDaytime: 25,
                weekend: 20,
                age80Plus: 15,
            ),
            $this->sideCounts(
                total: 100,
                withPhysician: 50,
                resus: 20,
                cathlab: 10,
                urgencyEmergency: 30,
                nightDaytime: 25,
                weekend: 20,
                age80Plus: 15,
            ),
        );

        self::assertLessThanOrEqual(2, \count($insights));
    }

    public function testEmitsAgeYoungInsightWhenMedianAgeMuchLower(): void
    {
        $ids = $this->insightIds($this->engine->build(
            $this->sideCounts(total: 100, medianAge: 30.0),
            $this->sideCounts(total: 100, medianAge: 50.0),
        ));

        self::assertContains('age_young', $ids);
        self::assertNotContains('age_old', $ids);
    }

    public function testEmitsAgeOldInsightWhenMedianAgeMuchHigher(): void
    {
        $ids = $this->insightIds($this->engine->build(
            $this->sideCounts(total: 100, medianAge: 72.0),
            $this->sideCounts(total: 100, medianAge: 50.0),
        ));

        self::assertContains('age_old', $ids);
        self::assertNotContains('age_young', $ids);
    }

    public function testEmitsTransportTimeLongInsightWhenMedianMuchHigher(): void
    {
        $ids = $this->insightIds($this->engine->build(
            $this->sideCounts(total: 100, meanTransportMinutes: 36.0),
            $this->sideCounts(total: 100, meanTransportMinutes: 15.0),
        ));

        self::assertContains('transport_time_long', $ids);
        self::assertNotContains('transport_time_short', $ids);
    }

    public function testEmitsTransportTimeShortInsightWhenMedianMuchLower(): void
    {
        $ids = $this->insightIds($this->engine->build(
            $this->sideCounts(total: 100, meanTransportMinutes: 12.0),
            $this->sideCounts(total: 100, meanTransportMinutes: 30.0),
        ));

        self::assertContains('transport_time_short', $ids);
        self::assertNotContains('transport_time_long', $ids);
    }

    /**
     * @param list<InsightCompareInsight> $insights
     *
     * @return list<string>
     */
    private function insightIds(array $insights): array
    {
        return array_map(static fn (InsightCompareInsight $insight): string => $insight->id, $insights);
    }

    private function sideCounts(
        int $total = 100,
        int $withPhysician = 0,
        int $resus = 0,
        int $cathlab = 0,
        int $urgencyEmergency = 0,
        int $nightDaytime = 0,
        int $weekend = 0,
        int $age80Plus = 0,
        int $cpr = 0,
        int $ventilated = 0,
        int $shock = 0,
        int $infectious = 0,
        ?float $medianAge = null,
        ?float $meanTransportMinutes = null,
    ): InsightCompareSideCounts {
        return new InsightCompareSideCounts(
            $total,
            $withPhysician,
            $resus,
            $cathlab,
            $cpr,
            $ventilated,
            $shock,
            0,
            0,
            $infectious,
            $urgencyEmergency,
            0,
            0,
            $nightDaytime,
            $weekend,
            $age80Plus,
            0,
            0,
            0,
            0,
            0,
            $medianAge,
            $meanTransportMinutes,
        );
    }
}
