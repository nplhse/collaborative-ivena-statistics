<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\CaseFlow\Application;

use App\Statistics\CaseFlow\Application\CaseFlowInsightEngine;
use App\Statistics\CaseFlow\Application\DTO\CaseFlowMode;
use App\Statistics\CaseFlow\Infrastructure\Query\Dto\CaseFlowOriginRow;
use App\Statistics\CaseFlow\Infrastructure\Query\Dto\CaseFlowRegionalMetricsRow;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CaseFlowInsightEngineTest extends TestCase
{
    private CaseFlowInsightEngine $engine;

    #[\Override]
    protected function setUp(): void
    {
        $this->engine = new CaseFlowInsightEngine();
    }

    public function testBuildReturnsRegionalInsightForHighRegionalShare(): void
    {
        $metrics = new CaseFlowRegionalMetricsRow(200, 150, 80, 40, 35.0, 34.0);
        $insights = $this->engine->build(
            CaseFlowMode::SystemFlow,
            $metrics,
            [],
            ['meanTransport' => 30.0, 'fullTierPercent' => 30.0],
        );

        self::assertNotEmpty($insights);
        self::assertSame('predominantly_regional', $insights[0]->id);
        // #2998: 150 of 200; the badge and the sentence get the share, the template formats it.
        self::assertSame(75.0, $insights[0]->badgeShare);
        self::assertSame(['share' => 75.0], $insights[0]->translationParams);
    }

    public function testBuildAddsInflowInsightWhenShareIsHigh(): void
    {
        $metrics = new CaseFlowRegionalMetricsRow(200, 80, 40, 30, 30.0, 29.0, 50, 70);
        $insights = $this->engine->build(
            CaseFlowMode::SystemFlow,
            $metrics,
            [],
            ['meanTransport' => 30.0, 'fullTierPercent' => 20.0],
        );

        $ids = array_map(static fn (\App\Statistics\CaseFlow\Application\DTO\CaseFlowInsight $i): string => $i->id, $insights);
        self::assertContains('significant_inflow', $ids);
    }

    public function testBuildReturnsEmptyWhenBelowMinimumCases(): void
    {
        $metrics = new CaseFlowRegionalMetricsRow(10, 8, 2, 1, 20.0, 19.0);
        $insights = $this->engine->build(
            CaseFlowMode::SystemFlow,
            $metrics,
            [],
            ['meanTransport' => 30.0, 'fullTierPercent' => 30.0],
        );

        self::assertSame([], $insights);
    }

    public function testBuildAddsUrgencyConcentrationInsight(): void
    {
        $metrics = new CaseFlowRegionalMetricsRow(200, 100, 50, 100, 30.0, 29.0);
        $origins = [
            new CaseFlowOriginRow(1, 'Frankfurt', 120, 50),
            new CaseFlowOriginRow(2, 'Kassel', 80, 10),
        ];

        $insights = $this->engine->build(
            CaseFlowMode::SystemFlow,
            $metrics,
            $origins,
            ['meanTransport' => 30.0, 'fullTierPercent' => 20.0],
        );

        $ids = array_map(static fn (\App\Statistics\CaseFlow\Application\DTO\CaseFlowInsight $i): string => $i->id, $insights);
        self::assertContains('urgency_concentration_origin', $ids);
    }

    public function testBuildAddsCentralizationInsightWhenShareExceedsThreshold(): void
    {
        $metrics = new CaseFlowRegionalMetricsRow(200, 100, 120, 40, 35.0, 34.0);
        $insights = $this->engine->build(
            CaseFlowMode::SystemFlow,
            $metrics,
            [],
            ['meanTransport' => 30.0, 'fullTierPercent' => 30.0],
        );

        $ids = array_map(static fn (\App\Statistics\CaseFlow\Application\DTO\CaseFlowInsight $i): string => $i->id, $insights);
        self::assertContains('high_centralization', $ids);
    }

    public function testBuildAddsTransportInsightWhenMeanExceedsBaseline(): void
    {
        $metrics = new CaseFlowRegionalMetricsRow(200, 100, 50, 40, 48.0, 45.0);
        $insights = $this->engine->build(
            CaseFlowMode::SystemFlow,
            $metrics,
            [],
            ['meanTransport' => 30.0, 'fullTierPercent' => 20.0],
        );

        $ids = array_map(static fn (\App\Statistics\CaseFlow\Application\DTO\CaseFlowInsight $i): string => $i->id, $insights);
        self::assertContains('elevated_transport_time', $ids);
    }

    /** #2869: a mean whose values fail the cell rule is not compared with the baseline. */
    public function testTransportInsightIsLeftOutWhenTheMeanIsHidden(): void
    {
        $metrics = new CaseFlowRegionalMetricsRow(200, 100, 50, 40, 48.0, 45.0);
        $insights = $this->engine->build(
            CaseFlowMode::SystemFlow,
            $metrics,
            [],
            ['meanTransport' => 30.0, 'fullTierPercent' => 20.0],
            transportShown: false,
        );

        $ids = array_map(static fn (\App\Statistics\CaseFlow\Application\DTO\CaseFlowInsight $i): string => $i->id, $insights);
        self::assertNotContains('elevated_transport_time', $ids);
    }

    public function testTransportInsightFormatsMinutesToOneDecimal(): void
    {
        $metrics = new CaseFlowRegionalMetricsRow(200, 100, 50, 40, 17.34, 16.0);
        $insights = $this->engine->build(
            CaseFlowMode::SystemFlow,
            $metrics,
            [],
            ['meanTransport' => 10.16, 'fullTierPercent' => 20.0],
        );

        $transportInsights = array_values(array_filter(
            $insights,
            static fn (\App\Statistics\CaseFlow\Application\DTO\CaseFlowInsight $insight): bool => 'elevated_transport_time' === $insight->id,
        ));

        self::assertCount(1, $transportInsights);
        self::assertSame(17.3, $transportInsights[0]->translationParams['mean']);
        self::assertSame(10.2, $transportInsights[0]->translationParams['baselineMean']);
    }

    /**
     * 60 % full-tier share (120 of 200) is above the fixed threshold of 45 %, so treating a withheld baseline as 0 %
     * would show the centralization insight (#2541). The regional insight (160 of 200) does not use the baseline.
     */
    public function testWithheldBaselineLeavesOutOnlyTheInsightsThatUseIt(): void
    {
        $metrics = new CaseFlowRegionalMetricsRow(200, 160, 120, 40, 48.0, 45.0);
        $ids = static fn (array $insights): array => array_column($insights, 'id');

        $withBaseline = $this->engine->build(
            CaseFlowMode::SystemFlow,
            $metrics,
            [],
            ['meanTransport' => 30.0, 'fullTierPercent' => 30.0],
        );
        self::assertEqualsCanonicalizing(
            ['predominantly_regional', 'high_centralization', 'elevated_transport_time'],
            $ids($withBaseline),
        );

        self::assertSame(['predominantly_regional'], $ids($this->engine->build(CaseFlowMode::SystemFlow, $metrics, [], null)));
    }

    /**
     * Five insights apply: 60 % full tier (score 90), 80 % regional (80), 48 instead of 30 minutes (80), half of the
     * emergencies from Frankfurt (60) and 20 % inflow (30). The one with the lowest score is left out.
     */
    public function testBuildLimitsInsightsToFourCandidates(): void
    {
        $metrics = new CaseFlowRegionalMetricsRow(200, 160, 120, 100, 48.0, 45.0, inflowCases: 40);
        $origins = [
            new CaseFlowOriginRow(1, 'Frankfurt', 120, 50),
        ];

        $insights = $this->engine->build(
            CaseFlowMode::SystemFlow,
            $metrics,
            $origins,
            ['meanTransport' => 30.0, 'fullTierPercent' => 30.0],
        );

        self::assertSame(
            ['high_centralization', 'predominantly_regional', 'elevated_transport_time', 'urgency_concentration_origin'],
            array_column($insights, 'id'),
        );
    }

    /**
     * 40 cases are above the minimum for one hospital (30) and below the one for the whole system (100).
     *
     * @param list<string> $expected
     */
    #[DataProvider('minimumCases')]
    public function testTheMinimumOfCasesDependsOnTheMode(CaseFlowMode $mode, array $expected): void
    {
        // 30 of 40 cases are regional, 20 of 40 go to a full-tier hospital.
        $metrics = new CaseFlowRegionalMetricsRow(40, 30, 20, 10, 25.0, 24.0);

        $insights = $this->engine->build($mode, $metrics, [], ['meanTransport' => 30.0, 'fullTierPercent' => 30.0]);

        self::assertSame($expected, array_column($insights, 'id'));
    }

    /**
     * @return iterable<string, array{CaseFlowMode, list<string>}>
     */
    public static function minimumCases(): iterable
    {
        yield 'one hospital' => [CaseFlowMode::HospitalOrigin, ['predominantly_regional', 'high_centralization']];
        yield 'whole system' => [CaseFlowMode::SystemFlow, []];
    }
}
