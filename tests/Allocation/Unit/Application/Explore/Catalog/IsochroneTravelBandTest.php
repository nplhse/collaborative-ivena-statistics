<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\Application\Explore\Catalog;

use App\Allocation\Application\Explore\Catalog\IsochroneTravelBand;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class IsochroneTravelBandTest extends TestCase
{
    #[DataProvider('missingTimestampProvider')]
    public function testMinutesBetweenReturnsNullWhenTimestampsAreMissing(?\DateTimeImmutable $createdAt, ?\DateTimeImmutable $arrivalAt): void
    {
        $minutes = IsochroneTravelBand::minutesBetween($createdAt, $arrivalAt);

        self::assertNull($minutes);
    }

    /**
     * @return iterable<string, array{?\DateTimeImmutable, ?\DateTimeImmutable}>
     */
    public static function missingTimestampProvider(): iterable
    {
        yield 'created missing' => [null, new \DateTimeImmutable('2025-01-01 10:00:00')];
        yield 'arrival missing' => [new \DateTimeImmutable('2025-01-01 10:00:00'), null];
        yield 'both missing' => [null, null];
    }

    public function testMinutesBetweenRoundsToNearestMinute(): void
    {
        $createdAt = new \DateTimeImmutable('2025-01-01 10:00:00');
        $arrivalAt = $createdAt->modify('+8 minutes +20 seconds');

        $minutes = IsochroneTravelBand::minutesBetween($createdAt, $arrivalAt);

        self::assertSame(8, $minutes);
    }

    public function testMinutesBetweenReturnsNullWhenArrivalIsBeforeCreated(): void
    {
        $createdAt = new \DateTimeImmutable('2025-01-01 10:00:00');
        $arrivalAt = $createdAt->modify('-1 minute');

        $minutes = IsochroneTravelBand::minutesBetween($createdAt, $arrivalAt);

        self::assertNull($minutes);
    }

    #[DataProvider('highlightMinutesProvider')]
    public function testHighlightMinutesMapsRecordedDurationOntoFiveMinuteBands(?int $recordedMinutes, ?int $expectedBand): void
    {
        $band = IsochroneTravelBand::highlightMinutes($recordedMinutes);

        self::assertSame($expectedBand, $band);
    }

    #[DataProvider('exceedsMaximumProvider')]
    public function testExceedsMaximumOnlyAboveTheLastBand(?int $recordedMinutes, bool $expectedExceeds): void
    {
        $exceeds = IsochroneTravelBand::exceedsMaximum($recordedMinutes);

        self::assertSame($expectedExceeds, $exceeds);
    }

    /**
     * @return iterable<string, array{?int, ?int}>
     */
    public static function highlightMinutesProvider(): iterable
    {
        yield 'missing' => [null, null];
        yield 'zero' => [0, null];
        yield 'negative' => [-4, null];
        yield 'one_minute' => [1, 5];
        yield 'eight_minutes' => [8, 10];
        yield 'ten_minutes' => [10, 10];
        yield 'fifty_minutes' => [50, 50];
        yield 'over_fifty' => [51, 50];
    }

    /**
     * @return iterable<string, array{?int, bool}>
     */
    public static function exceedsMaximumProvider(): iterable
    {
        yield 'missing' => [null, false];
        yield 'zero' => [0, false];
        yield 'negative' => [-4, false];
        yield 'one_minute' => [1, false];
        yield 'eight_minutes' => [8, false];
        yield 'ten_minutes' => [10, false];
        yield 'fifty_minutes' => [50, false];
        yield 'over_fifty' => [51, true];
    }

    public function testCollectionForRecordedMinutesKeepsMatchingBandOnly(): void
    {
        $five = [
            'type' => 'Feature',
            'properties' => ['value' => 300],
            'geometry' => ['type' => 'Polygon', 'coordinates' => []],
        ];
        $ten = [
            'type' => 'Feature',
            'properties' => ['value' => 600],
            'geometry' => ['type' => 'Polygon', 'coordinates' => []],
        ];
        $catalog = [
            'type' => 'FeatureCollection',
            'features' => [$five, $ten],
        ];

        $band = IsochroneTravelBand::collectionForRecordedMinutes($catalog, 8);

        self::assertIsArray($band);
        self::assertSame([$ten], $band['features']);
    }

    #[DataProvider('unmatchedRecordedMinutesProvider')]
    public function testCollectionForRecordedMinutesReturnsNullWithoutMatch(?int $recordedMinutes): void
    {
        $catalog = [
            'type' => 'FeatureCollection',
            'features' => [
                [
                    'type' => 'Feature',
                    'properties' => ['value' => 300],
                    'geometry' => ['type' => 'Polygon', 'coordinates' => []],
                ],
            ],
        ];

        $band = IsochroneTravelBand::collectionForRecordedMinutes($catalog, $recordedMinutes);

        self::assertNull($band);
    }

    /**
     * @return iterable<string, array{?int}>
     */
    public static function unmatchedRecordedMinutesProvider(): iterable
    {
        yield 'band not in catalog' => [8];
        yield 'missing duration' => [null];
    }
}
