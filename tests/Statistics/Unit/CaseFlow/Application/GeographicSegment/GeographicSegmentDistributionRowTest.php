<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\CaseFlow\Application\GeographicSegment;

use App\Statistics\CaseFlow\Application\GeographicSegment\GeographicSegmentCategoryCount;
use App\Statistics\CaseFlow\Application\GeographicSegment\GeographicSegmentDistributionRow;
use PHPUnit\Framework\TestCase;

final class GeographicSegmentDistributionRowTest extends TestCase
{
    public function testFromCategoryRoundsDisplayAfterUnroundedDelta(): void
    {
        $row = GeographicSegmentDistributionRow::fromCategory(
            'label.urgency.emergency',
            new GeographicSegmentCategoryCount(2146, 1682),
            10_000,
            10_000,
            true,
            'bg-red',
        );

        self::assertSame('label.urgency.emergency', $row->labelTranslationKey);
        self::assertSame(2146, $row->count);
        self::assertSame(21.5, $row->segmentPercent);
        self::assertSame(16.8, $row->referencePercent);
        self::assertSame(4.6, $row->deltaPp);
        self::assertSame('bg-red', $row->barClass);
    }

    public function testFromCategoryOmitsReferenceWhenNotComparing(): void
    {
        $row = GeographicSegmentDistributionRow::fromCategory(
            'label.urgency.emergency',
            new GeographicSegmentCategoryCount(8, 8),
            12,
            12,
            false,
        );

        self::assertSame(8, $row->count);
        self::assertSame(66.7, $row->segmentPercent);
        self::assertNull($row->referencePercent);
        self::assertNull($row->deltaPp);
    }

    public function testFromCategoryKeepsZeroSegmentCountAgainstReference(): void
    {
        $row = GeographicSegmentDistributionRow::fromCategory(
            'label.urgency.inpatient',
            new GeographicSegmentCategoryCount(0, 5),
            10,
            20,
            true,
        );

        self::assertSame(0, $row->count);
        self::assertSame(0.0, $row->segmentPercent);
        self::assertSame(25.0, $row->referencePercent);
        self::assertSame(-25.0, $row->deltaPp);
    }

    public function testFromCategoryNullsReferenceWhenPopulationIsEmpty(): void
    {
        $row = GeographicSegmentDistributionRow::fromCategory(
            'label.urgency.emergency',
            GeographicSegmentCategoryCount::empty(),
            0,
            0,
            true,
        );

        self::assertSame(0, $row->count);
        self::assertSame(0.0, $row->segmentPercent);
        self::assertNull($row->referencePercent);
        self::assertNull($row->deltaPp);
    }

    /**
     * #2516: a hidden segment cell keeps neither count nor share, and its delta is left out; the reference stays.
     */
    public function testHiddenSegmentCellKeepsOnlyItsTextAndTheReference(): void
    {
        $row = GeographicSegmentDistributionRow::fromCategory(
            'label.urgency.inpatient',
            new GeographicSegmentCategoryCount(6, 20),
            40,
            80,
            true,
            hiddenLabel: '< 3 hospitals',
        );

        self::assertNull($row->count);
        self::assertNull($row->segmentPercent);
        self::assertSame('< 3 hospitals', $row->hiddenLabel);
        // 20 / 80 = 25 %.
        self::assertSame(25.0, $row->referencePercent);
        self::assertNull($row->deltaPp);
        self::assertNull($row->referenceHiddenLabel);
    }

    public function testHiddenReferenceCellLeavesOutReferenceShareAndDelta(): void
    {
        $row = GeographicSegmentDistributionRow::fromCategory(
            'label.urgency.inpatient',
            new GeographicSegmentCategoryCount(12, 15),
            40,
            80,
            true,
            referenceHiddenLabel: 'hidden',
        );

        self::assertSame(12, $row->count);
        // 12 / 40 = 30 %.
        self::assertSame(30.0, $row->segmentPercent);
        self::assertNull($row->referencePercent);
        self::assertNull($row->deltaPp);
        self::assertSame('hidden', $row->referenceHiddenLabel);
    }

    public function testReferenceTextIsDroppedWithoutComparison(): void
    {
        $row = GeographicSegmentDistributionRow::fromCategory(
            'label.urgency.inpatient',
            new GeographicSegmentCategoryCount(12, 12),
            40,
            40,
            false,
            referenceHiddenLabel: 'hidden',
        );

        self::assertNull($row->referenceHiddenLabel);
        self::assertSame(30.0, $row->segmentPercent);
    }
}
