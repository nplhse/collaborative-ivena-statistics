<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\CaseFlow\Application\GeographicSegment;

use App\Statistics\Application\IsochroneOriginMap\Dto\IsochroneOriginBandView;
use App\Statistics\Application\IsochroneOriginMap\Dto\IsochroneOriginHeatmapView;
use App\Statistics\CaseFlow\Application\DTO\CaseFlowDashboardResult;
use App\Statistics\CaseFlow\Application\DTO\CaseFlowKpiSet;
use App\Statistics\CaseFlow\Application\DTO\CaseFlowMapFeature;
use App\Statistics\CaseFlow\Application\DTO\CaseFlowMode;
use App\Statistics\CaseFlow\Application\GeographicSegment\GeographicSegment;
use App\Statistics\CaseFlow\Application\GeographicSegment\GeographicSegmentCatalog;
use App\Statistics\CaseFlow\Application\GeographicSegment\GeographicSegmentCatalogFactory;
use App\Statistics\CaseFlow\Application\GeographicSegment\GeographicSegmentOption;
use App\Statistics\CaseFlow\Infrastructure\Query\GeographicSegmentSql;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GeographicSegmentCatalogFactoryTest extends TestCase
{
    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function pickerValues(): iterable
    {
        yield 'origin with enough cases' => ['origin:1', true];
        yield 'suppressed origin' => ['origin:2', false];
        yield 'travel band with cases' => ['travel:10_20', true];
        yield 'travel band without cases' => ['travel:20_30', false];
        yield 'unknown travel time' => ['travel:unknown', true];
        yield 'beyond the largest isochrone' => ['travel:beyond_max', true];
    }

    #[DataProvider('pickerValues')]
    public function testPickerOmitsSuppressedOriginsAndAddsTravelBandsForHospital(string $value, bool $expected): void
    {
        $catalog = $this->hospitalCatalog();

        $pickerValues = $this->queryValues($catalog->pickerOptions());

        self::assertSame($expected, \in_array($value, $pickerValues, true));
    }

    public function testPickerOriginOptionsHoldOnlyTheShownOrigins(): void
    {
        $catalog = $this->hospitalCatalog();

        $originValues = $this->queryValues($catalog->pickerOriginOptions());

        self::assertSame(['origin:1'], $originValues);
    }

    public function testPickerTravelOptionsHoldTheTravelBands(): void
    {
        $catalog = $this->hospitalCatalog();

        $travelValues = $this->queryValues($catalog->pickerTravelOptions());

        self::assertContains('travel:10_20', $travelValues);
    }

    public function testTheBeyondMaxBandIsSuppressedButStaysInThePicker(): void
    {
        $catalog = $this->hospitalCatalog();

        $beyond = $catalog->find(GeographicSegment::travelTimeBand('beyond_max'));

        self::assertNotNull($beyond);
        self::assertTrue($beyond->suppressed);
        self::assertTrue($beyond->showInPicker);
    }

    public function testAnUnknownOriginIsNotInTheCatalog(): void
    {
        $catalog = $this->hospitalCatalog();

        $segment = $catalog->find(GeographicSegment::originArea(99));

        self::assertNull($segment);
    }

    public function testUnknownTravelBandBelowThresholdIsOmittedAndUnmappedMinutesAreSkipped(): void
    {
        $catalog = new GeographicSegmentCatalogFactory()->fromMapFeatures(
            [new CaseFlowMapFeature(1, 'Kassel', 'kassel', 14, 100.0, false)],
            new IsochroneOriginHeatmapView(
                'Klinik',
                51.3,
                9.5,
                [
                    new IsochroneOriginBandView(15, 20, 1.0, 1.0, ['type' => 'Polygon', 'coordinates' => []], 'odd'),
                    new IsochroneOriginBandView(10, 11, 0.5, 0.5, ['type' => 'Polygon', 'coordinates' => []], '0–10 Min.'),
                ],
                4,
                0,
                15,
                11,
            ),
            true,
        );

        $pickerValues = array_map(
            static fn (GeographicSegmentOption $option): string => $option->segment->toQueryValue(),
            $catalog->pickerOptions(),
        );

        self::assertContains('origin:1', $pickerValues);
        self::assertContains('travel:under_10', $pickerValues);
        self::assertNotContains('travel:unknown', $pickerValues);
        self::assertNotContains('travel:beyond_max', $pickerValues);
    }

    public function testDispatchAreaCatalogOmitsTravelBandsEvenWhenIsochroneIsPresent(): void
    {
        $catalog = new GeographicSegmentCatalogFactory()->fromMapFeatures(
            [new CaseFlowMapFeature(1, 'Kassel', 'kassel', 14, 100.0, false)],
            new IsochroneOriginHeatmapView(
                'Klinik',
                51.3,
                9.5,
                [new IsochroneOriginBandView(20, 12, 0.5, 1.0, ['type' => 'Polygon', 'coordinates' => []], '10–20 Min.')],
                0,
                0,
                12,
                12,
            ),
            false,
        );

        $pickerValues = array_map(
            static fn (GeographicSegmentOption $option): string => $option->segment->toQueryValue(),
            $catalog->pickerOptions(),
        );

        self::assertSame(['origin:1'], $pickerValues);
        self::assertSame([], $catalog->pickerTravelOptions());
    }

    public function testSqlAppendAddsOriginPredicate(): void
    {
        [$where, $params, $types] = GeographicSegmentSql::append(
            '1 = 1',
            [],
            [],
            GeographicSegment::originArea(9),
        );

        self::assertSame('1 = 1 AND asp.dispatch_area_id = :geo_segment_origin_id', $where);
        self::assertSame(9, $params['geo_segment_origin_id']);
        self::assertSame([], $types);
    }

    public function testSqlAppendWithoutSegmentLeavesTheQueryUnchanged(): void
    {
        [$where, $params, $types] = GeographicSegmentSql::append('1 = 1', [], [], null);

        self::assertSame('1 = 1', $where);
        self::assertSame([], $params);
        self::assertSame([], $types);
    }

    public function testSqlAppendAddsTravelBandPredicateAndKeepsExistingParameters(): void
    {
        [$where, $params] = GeographicSegmentSql::append(
            'asp.hospital_id = :hid',
            ['hid' => 3],
            [],
            GeographicSegment::travelTimeBand('10_20'),
            'asp',
        );

        self::assertStringContainsString('AND asp.transport_time_minutes >= :geo_segment_travel_min', $where);
        self::assertSame(3, $params['hid']);
        self::assertSame(10, $params['geo_segment_travel_min']);
        self::assertSame(20, $params['geo_segment_travel_max']);
    }

    private function hospitalCatalog(): GeographicSegmentCatalog
    {
        return new GeographicSegmentCatalogFactory()->fromDashboardResult(new CaseFlowDashboardResult(
            CaseFlowMode::HospitalOrigin,
            new CaseFlowKpiSet(24, 100.0, null, 20.0, 'Kassel', 100.0, 0.0, 10.0),
            [],
            [],
            [],
            [],
            [],
            null,
            null,
            null,
            [],
            [
                new CaseFlowMapFeature(1, 'Kassel', 'kassel', 14, 58.3, false),
                new CaseFlowMapFeature(2, 'Marburg', 'marburg', 4, 0.0, true),
            ],
            null,
            null,
            isochrone: new IsochroneOriginHeatmapView(
                'Klinik',
                51.3,
                9.5,
                [
                    new IsochroneOriginBandView(20, 12, 0.5, 1.0, ['type' => 'Polygon', 'coordinates' => []], '10–20 Min.'),
                    new IsochroneOriginBandView(30, 0, 0.0, 0.0, ['type' => 'Polygon', 'coordinates' => []], '20–30 Min.'),
                ],
                11,
                2,
                24,
                12,
            ),
            singleHospital: true,
        ));
    }

    /**
     * @param list<GeographicSegmentOption> $options
     *
     * @return list<string>
     */
    private function queryValues(array $options): array
    {
        return array_map(static fn (GeographicSegmentOption $option): string => $option->segment->toQueryValue(), $options);
    }
}
