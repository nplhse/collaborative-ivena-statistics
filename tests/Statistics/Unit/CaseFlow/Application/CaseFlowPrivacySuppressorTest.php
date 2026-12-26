<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\CaseFlow\Application;

use App\Statistics\Application\Mapping\AllocationStatsHospitalTierProjectionCode;
use App\Statistics\CaseFlow\Application\CaseFlowPrivacyPolicy;
use App\Statistics\CaseFlow\Application\CaseFlowPrivacySuppressor;
use App\Statistics\CaseFlow\Application\DTO\CaseFlowMapFeature;
use App\Statistics\CaseFlow\Application\DTO\CaseFlowOriginSlice;
use App\Statistics\CaseFlow\Infrastructure\Query\Dto\CaseFlowDestinationPoolRow;
use App\Statistics\CaseFlow\Infrastructure\Query\Dto\CaseFlowOriginRow;
use App\Statistics\GeographicMap\Application\DTO\GeographicHospitalPin;
use App\Statistics\GeographicMap\Infrastructure\Query\GeographicDestinationHospitalRow;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CaseFlowPrivacySuppressorTest extends TestCase
{
    private CaseFlowPrivacySuppressor $suppressor;

    #[\Override]
    protected function setUp(): void
    {
        $this->suppressor = new CaseFlowPrivacySuppressor();
    }

    public function testSuppressOriginDistributionMergesSmallGroups(): void
    {
        $rows = [
            new CaseFlowOriginRow(1, 'Frankfurt', 100, 40),
            new CaseFlowOriginRow(2, 'Darmstadt', 5, 1),
            new CaseFlowOriginRow(3, 'Kassel', 8, 2),
        ];

        $slices = $this->suppressor->suppressOriginDistribution($rows, 113, null);

        self::assertCount(2, $slices);
        self::assertSame('Frankfurt', $slices[0]->originName);
        self::assertSame(CaseFlowPrivacyPolicy::OTHER_ORIGIN_KEY, $slices[1]->originName);
        self::assertSame(13, $slices[1]->caseCount);
    }

    public function testBuildMapFeaturesLeavesOutSmallCells(): void
    {
        $rows = [
            new CaseFlowOriginRow(1, 'Frankfurt', 50, 10),
            new CaseFlowOriginRow(2, 'Darmstadt', 5, 1),
        ];

        $features = $this->suppressor->buildMapFeatures(
            $rows,
            55,
            static fn (int $id, string $name): string => strtolower($name),
            null,
        );

        self::assertCount(1, $features);
        self::assertFalse($features[0]->suppressed);
        self::assertSame(50, $features[0]->caseCount);
        self::assertSame('frankfurt', $features[0]->geoFeatureKey);
        // 50 of 55: the share stays against all origin rows, including the one left out.
        self::assertSame(90.9, round($features[0]->sharePercent, 1));
    }

    /**
     * #1767: A = 50, B = 30, C = 4. The origin bar shows "Other" = 4; if the map named C as suppressed, that would
     * be C's exact count. The map must not mention C at all.
     */
    public function testASingleSmallOriginCannotBeMatchedToTheOtherBar(): void
    {
        $rows = [
            new CaseFlowOriginRow(1, 'Kassel', 50, 10),
            new CaseFlowOriginRow(2, 'Marburg', 30, 5),
            new CaseFlowOriginRow(3, 'Fulda', 4, 1),
        ];

        $slices = $this->suppressor->suppressOriginDistribution($rows, 84, null);
        $features = $this->suppressor->buildMapFeatures(
            $rows,
            84,
            static fn (int $id, string $name): string => strtolower($name),
            null,
        );

        self::assertSame(CaseFlowPrivacyPolicy::OTHER_ORIGIN_KEY, $slices[2]->originName);
        self::assertSame(4, $slices[2]->caseCount);
        self::assertSame(['Kassel', 'Marburg'], array_map(static fn (CaseFlowMapFeature $feature): string => $feature->originName, $features));
        self::assertNotContains(3, array_map(static fn (CaseFlowMapFeature $feature): int => $feature->dispatchAreaId, $features));
    }

    /**
     * #3292: Kassel sent 50 cases to hospital 1 only, Marburg 30 cases to the hospitals 1, 2 and 3. Total 80.
     *
     * @param list<int>|null           $ownHospitalIds
     * @param list<array{string, int}> $expectedBars
     * @param list<string>             $expectedAreas
     */
    #[DataProvider('viewersOfASingleHospitalOrigin')]
    public function testAnOriginWithTooFewHospitalsIsNotNamed(?array $ownHospitalIds, array $expectedBars, array $expectedAreas): void
    {
        $rows = [
            new CaseFlowOriginRow(1, 'Kassel', 50, 20, [1], [1]),
            new CaseFlowOriginRow(2, 'Marburg', 30, 5, [1, 2, 3], [1]),
        ];

        $bars = $this->suppressor->suppressOriginDistribution($rows, 80, $ownHospitalIds);
        $features = $this->suppressor->buildMapFeatures($rows, 80, static fn (int $id, string $name): string => $name, $ownHospitalIds);

        self::assertSame($expectedBars, array_map(static fn (CaseFlowOriginSlice $slice): array => [$slice->originName, $slice->caseCount], $bars));
        self::assertSame($expectedAreas, array_map(static fn (CaseFlowMapFeature $feature): string => $feature->originName, $features));
    }

    /**
     * @return iterable<string, array{list<int>|null, list<array{string, int}>, list<string>}>
     */
    public static function viewersOfASingleHospitalOrigin(): iterable
    {
        yield 'no own hospital' => [[], [['Marburg', 30], [CaseFlowPrivacyPolicy::OTHER_ORIGIN_KEY, 50]], ['Marburg']];
        yield 'owner of hospital 1' => [[1], [['Kassel', 50], ['Marburg', 30]], ['Kassel', 'Marburg']];
        yield 'administrator' => [null, [['Kassel', 50], ['Marburg', 30]], ['Kassel', 'Marburg']];
    }

    /**
     * #3292: both origins have 40 cases from three hospitals. The 20 emergencies of Kassel went to one hospital, those
     * of Marburg to three.
     */
    public function testAnInsightNamesAnOriginOnlyWhenItsEmergenciesPassTheCellRule(): void
    {
        $rows = [
            new CaseFlowOriginRow(1, 'Kassel', 40, 20, [1, 2, 3], [1]),
            new CaseFlowOriginRow(2, 'Marburg', 40, 20, [1, 2, 3], [1, 2, 3]),
        ];
        $names = static fn (array $origins): array => array_map(static fn (CaseFlowOriginRow $row): string => $row->originName, $origins);

        self::assertSame(['Marburg'], $names($this->suppressor->originsWithShownEmergencies($rows, [])));
        self::assertSame(['Kassel', 'Marburg'], $names($this->suppressor->originsWithShownEmergencies($rows, null)));
    }

    public function testSuppressDestinationPoolsMergesSmallPools(): void
    {
        // Pool 1 (5 cases, 1 hospital) alone would be one hospital's count; the smallest shown pool 2 joins it:
        // 35 cases at 5 hospitals (#1860).
        $rows = [
            new CaseFlowDestinationPoolRow('3', 100, 5),
            new CaseFlowDestinationPoolRow('2', 30, 4),
            new CaseFlowDestinationPoolRow('1', 5, 1),
        ];

        /** @var array<string, string> $labelKeysByPoolKey */
        $labelKeysByPoolKey = [
            (string) AllocationStatsHospitalTierProjectionCode::Full->value => 'stats.case_flow.tier.full',
            (string) AllocationStatsHospitalTierProjectionCode::Basic->value => 'stats.case_flow.tier.basic',
        ];

        $slices = $this->suppressor->suppressDestinationPools($rows, $labelKeysByPoolKey);

        self::assertCount(2, $slices);
        self::assertSame((string) AllocationStatsHospitalTierProjectionCode::Full->value, $slices[0]->poolKey);
        self::assertSame(CaseFlowPrivacyPolicy::SUPPRESSED_POOL_KEY, $slices[1]->poolKey);
        self::assertSame(35, $slices[1]->caseCount);
        self::assertSame(5, $slices[1]->hospitalCount);
    }

    public function testAMergedPoolThatStaysTooSmallTakesEveryPool(): void
    {
        // 25 cases at 2 hospitals fail; pool 3 joins (65 cases, 5 hospitals). Nothing is left to show on its own.
        $slices = $this->suppressor->suppressDestinationPools([
            new CaseFlowDestinationPoolRow('3', 40, 3),
            new CaseFlowDestinationPoolRow('1', 25, 2),
        ], []);

        self::assertCount(1, $slices);
        self::assertSame(65, $slices[0]->caseCount);
        self::assertTrue($slices[0]->suppressed);
    }

    public function testSuppressDestinationPoolsNeedsThreeHospitalsPerPool(): void
    {
        // All pools have enough cases; only the hospital count decides (#934). The merged pool needs three hospitals
        // as well, so pool 2 joins pool 1 (#1860).
        $rows = [
            new CaseFlowDestinationPoolRow('3', 40, 3),
            new CaseFlowDestinationPoolRow('2', 30, 3),
            new CaseFlowDestinationPoolRow('1', 25, 2),
        ];

        /** @var array<string, string> $labelKeysByPoolKey */
        $labelKeysByPoolKey = [
            (string) AllocationStatsHospitalTierProjectionCode::Full->value => 'stats.case_flow.tier.full',
            (string) AllocationStatsHospitalTierProjectionCode::Basic->value => 'stats.case_flow.tier.basic',
        ];

        $slices = $this->suppressor->suppressDestinationPools($rows, $labelKeysByPoolKey);

        self::assertCount(2, $slices);
        self::assertSame((string) AllocationStatsHospitalTierProjectionCode::Full->value, $slices[0]->poolKey);
        self::assertSame(40, $slices[0]->caseCount);
        self::assertSame(CaseFlowPrivacyPolicy::SUPPRESSED_POOL_KEY, $slices[1]->poolKey);
        self::assertSame(55, $slices[1]->caseCount);
    }

    public function testSuppressDestinationHospitalsDropsSmallNPins(): void
    {
        $rows = [
            new GeographicDestinationHospitalRow(
                1,
                'Large Hospital',
                50.1,
                8.6,
                20,
                3,
                1,
            ),
            new GeographicDestinationHospitalRow(
                2,
                'Small Hospital',
                50.2,
                8.7,
                4,
                1,
                1,
            ),
        ];

        $pinSet = $this->suppressor->suppressDestinationHospitals($rows, 24, null);

        self::assertCount(1, $pinSet->pins);
        self::assertSame('Large Hospital', $pinSet->pins[0]->name);
        self::assertSame(20, $pinSet->pins[0]->caseCount);
        self::assertFalse($pinSet->pins[0]->suppressed);
        self::assertTrue($pinSet->pins[0]->insideSelectedArea);
        self::assertSame(1, $pinSet->omittedInsideCount);
        self::assertSame(0, $pinSet->omittedOutsideCount);
    }

    public function testSuppressDestinationHospitalsMarksOutflowPins(): void
    {
        $rows = [
            new GeographicDestinationHospitalRow(
                1,
                'Inside Hospital',
                50.1,
                8.6,
                20,
                3,
                1,
                10,
            ),
            new GeographicDestinationHospitalRow(
                2,
                'Outside Hospital',
                50.2,
                8.7,
                12,
                3,
                1,
                99,
            ),
        ];

        $pinSet = $this->suppressor->suppressDestinationHospitals($rows, 32, null, 10);

        self::assertCount(2, $pinSet->pins);
        self::assertTrue($pinSet->pins[0]->insideSelectedArea);
        self::assertFalse($pinSet->pins[1]->insideSelectedArea);
        self::assertSame(0, $pinSet->omittedInsideCount);
        self::assertSame(0, $pinSet->omittedOutsideCount);
    }

    public function testSuppressDestinationHospitalsCountsOmittedOutflowPins(): void
    {
        $rows = [
            new GeographicDestinationHospitalRow(
                1,
                'Inside Hospital',
                50.1,
                8.6,
                20,
                3,
                1,
                10,
            ),
            new GeographicDestinationHospitalRow(
                2,
                'Small Outside Hospital',
                50.2,
                8.7,
                4,
                3,
                1,
                99,
            ),
            new GeographicDestinationHospitalRow(
                3,
                'No Coordinates Outside',
                null,
                null,
                40,
                3,
                1,
                99,
            ),
        ];

        $pinSet = $this->suppressor->suppressDestinationHospitals($rows, 64, null, 10);

        self::assertCount(1, $pinSet->pins);
        self::assertTrue($pinSet->pins[0]->insideSelectedArea);
        self::assertSame(0, $pinSet->omittedInsideCount);
        self::assertSame(2, $pinSet->omittedOutsideCount);
    }

    /**
     * #2516: a pin names one hospital. 20 + 12 = 32 cases; the viewer owns hospital 1 only. Pins of other hospitals
     * come from the candidates of the scope, not from the filtered rows.
     */
    public function testSuppressDestinationHospitalsShowsFiguresOnlyForOwnHospitals(): void
    {
        $rows = [
            $this->destination(1, 'Own Hospital', 50.1, 20, 10),
            $this->destination(2, 'Other Hospital', 50.2, 12, 99),
        ];
        $candidates = [
            $this->destination(1, 'Own Hospital', 50.1, 0, 10),
            $this->destination(2, 'Other Hospital', 50.2, 0, 99),
        ];

        $restricted = $this->suppressor->suppressDestinationHospitals($rows, 32, [1], 10, $candidates);

        self::assertCount(2, $restricted->pins);
        self::assertSame(20, $restricted->pins[0]->caseCount);
        self::assertSame(62.5, $restricted->pins[0]->sharePercent);
        self::assertSame('Other Hospital', $restricted->pins[1]->name);
        self::assertSame(50.2, $restricted->pins[1]->lat);
        self::assertNull($restricted->pins[1]->caseCount);
        self::assertNull($restricted->pins[1]->sharePercent);
        self::assertFalse($restricted->pins[1]->insideSelectedArea);

        $anonymous = $this->suppressor->suppressDestinationHospitals($rows, 32, [], 10, $candidates);
        self::assertSame([null, null], array_map(static fn (GeographicHospitalPin $pin): ?int => $pin->caseCount, $anonymous->pins));

        $administrator = $this->suppressor->suppressDestinationHospitals($rows, 32, null, 10, $candidates);
        // 12 / 32 = 37.5 %.
        self::assertSame(12, $administrator->pins[1]->caseCount);
        self::assertSame(37.5, $administrator->pins[1]->sharePercent);
    }

    /**
     * #2516: pins of other hospitals depend neither on their cases (0, 3, 9 or 30) nor on the filtered rows, and their
     * order does not rank them. 40 + 4 + 30 + 3 + 9 + 20 = 106 cases; the viewer owns hospitals 1 and 2.
     */
    public function testSuppressDestinationHospitalsPinsEveryCandidateOfTheScope(): void
    {
        $rows = [
            $this->destination(1, 'Own Large', 50.1, 40, 10),
            $this->destination(3, 'Zeta Other', 50.3, 30, 99),
            $this->destination(6, 'Other Without Coordinates', null, 20, 10),
            $this->destination(5, 'Alpha Other', 50.5, 9, 10),
            $this->destination(2, 'Own Small', 50.2, 4, 10),
            $this->destination(4, 'Beta Other', 50.4, 3, 99),
        ];
        // Candidates of the scope; Gamma (7) has no case in the selection.
        $candidates = [
            $this->destination(5, 'Alpha Other', 50.5, 0, 10),
            $this->destination(4, 'Beta Other', 50.4, 0, 99),
            $this->destination(7, 'Gamma Other', 50.7, 0, 10),
            $this->destination(1, 'Own Large', 50.1, 0, 10),
            $this->destination(2, 'Own Small', 50.2, 0, 10),
            $this->destination(3, 'Zeta Other', 50.3, 0, 99),
        ];

        $pinSet = $this->suppressor->suppressDestinationHospitals($rows, 106, [1, 2], 10, $candidates);

        // Own Large keeps its figures (40 / 106 = 37.7 %); Own Small (4 < 10) gets no pin; every other candidate gets a
        // pin without figures, by name; the hospital without coordinates is no candidate and not counted as omitted.
        self::assertSame(
            [
                ['Own Large', 40, 37.7, true],
                ['Alpha Other', null, null, true],
                ['Beta Other', null, null, false],
                ['Gamma Other', null, null, true],
                ['Zeta Other', null, null, false],
            ],
            array_map(
                static fn (GeographicHospitalPin $pin): array => [$pin->name, $pin->caseCount, null === $pin->sharePercent ? null : round($pin->sharePercent, 1), $pin->insideSelectedArea],
                $pinSet->pins,
            ),
        );
        self::assertSame(1, $pinSet->omittedInsideCount);
        self::assertSame(0, $pinSet->omittedOutsideCount);

        // Administrators keep the threshold and the figures and get no candidate pins: Alpha (9), Own Small (4),
        // the one without coordinates and Beta (3) get no pin.
        $administrator = $this->suppressor->suppressDestinationHospitals($rows, 106, null, 10, $candidates);
        self::assertSame(
            ['Own Large', 'Zeta Other'],
            array_map(static fn (GeographicHospitalPin $pin): string => $pin->name, $administrator->pins),
        );
        self::assertSame(3, $administrator->omittedInsideCount);
        self::assertSame(1, $administrator->omittedOutsideCount);
    }

    private function destination(int $id, string $name, ?float $lat, int $cases, int $area): GeographicDestinationHospitalRow
    {
        return new GeographicDestinationHospitalRow($id, $name, $lat, null === $lat ? null : 8.6, $cases, 2, 1, $area);
    }

    public function testSummarizeUnshapedOriginsCountsCasesWithoutPolygon(): void
    {
        // 100 cases in the denominator; Frankfurt (50) and Darmstadt (5, suppressed on the map) have a polygon.
        // Mainz (30) and Aschaffenburg (15) have none: 45 of 100 cases = 45.0 % are not drawn.
        $rows = [
            new CaseFlowOriginRow(1, 'Frankfurt', 50, 10),
            new CaseFlowOriginRow(3, 'Mainz', 30, 5),
            new CaseFlowOriginRow(4, 'Aschaffenburg', 15, 2),
            new CaseFlowOriginRow(2, 'Darmstadt', 5, 1),
        ];

        $unshaped = $this->suppressor->summarizeUnshapedOrigins(
            $rows,
            100,
            static fn (int $id, string $name): string => strtolower($name),
            static fn (string $key): bool => \in_array($key, ['frankfurt', 'darmstadt'], true),
        );

        self::assertFalse($unshaped->suppressed);
        self::assertFalse($unshaped->isEmpty());
        self::assertSame(45, $unshaped->caseCount);
        self::assertSame(45.0, $unshaped->sharePercent);
    }

    public function testSummarizeUnshapedOriginsWithholdsCountBelowPrivacyThreshold(): void
    {
        // Mainz (4) + Aschaffenburg (5) = 9 cases without polygon, below MIN_CASES_PER_CELL (10).
        $rows = [
            new CaseFlowOriginRow(1, 'Frankfurt', 91, 10),
            new CaseFlowOriginRow(4, 'Aschaffenburg', 5, 1),
            new CaseFlowOriginRow(3, 'Mainz', 4, 1),
        ];

        $unshaped = $this->suppressor->summarizeUnshapedOrigins(
            $rows,
            100,
            static fn (int $id, string $name): string => strtolower($name),
            static fn (string $key): bool => 'frankfurt' === $key,
        );

        self::assertTrue($unshaped->suppressed);
        self::assertFalse($unshaped->isEmpty());
        self::assertSame(0, $unshaped->caseCount);
        self::assertSame(0.0, $unshaped->sharePercent);
    }

    public function testSummarizeUnshapedOriginsIsEmptyWhenEveryOriginHasPolygon(): void
    {
        $rows = [
            new CaseFlowOriginRow(1, 'Frankfurt', 60, 10),
            new CaseFlowOriginRow(2, 'Darmstadt', 40, 5),
        ];

        $unshaped = $this->suppressor->summarizeUnshapedOrigins(
            $rows,
            100,
            static fn (int $id, string $name): string => strtolower($name),
            static fn (string $key): bool => true,
        );

        self::assertTrue($unshaped->isEmpty());
    }
}
