<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\Domain\Enum;

use App\Allocation\Domain\Enum\IndicationRawReviewWorklistSegment as Segment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class IndicationRawReviewWorklistSegmentTest extends TestCase
{
    public function testTheLegacyTopOpenSegmentIsNoTab(): void
    {
        self::assertSame(
            [Segment::Open, Segment::Unreviewed, Segment::NeedsReview, Segment::New, Segment::Matched, Segment::NotMatchable, Segment::Ignored],
            Segment::tabOrder(),
        );
    }

    #[DataProvider('segmentProvider')]
    public function testASegmentMapsToItsWorklistTabAndOpenState(Segment $segment, Segment $tab, bool $open): void
    {
        self::assertSame([$tab, $open], [$segment->forWorklist(), $segment->isOpenSegment()]);
    }

    /**
     * @return array<string, array{segment: Segment, tab: Segment, open: bool}>
     */
    public static function segmentProvider(): array
    {
        return [
            'open' => ['segment' => Segment::Open, 'tab' => Segment::Open, 'open' => true],
            'unreviewed' => ['segment' => Segment::Unreviewed, 'tab' => Segment::Unreviewed, 'open' => false],
            'needs review' => ['segment' => Segment::NeedsReview, 'tab' => Segment::NeedsReview, 'open' => false],
            'new' => ['segment' => Segment::New, 'tab' => Segment::New, 'open' => true],
            'top open shows the open tab' => ['segment' => Segment::TopOpen, 'tab' => Segment::Open, 'open' => true],
            'matched' => ['segment' => Segment::Matched, 'tab' => Segment::Matched, 'open' => false],
            'not matchable' => ['segment' => Segment::NotMatchable, 'tab' => Segment::NotMatchable, 'open' => false],
            'ignored' => ['segment' => Segment::Ignored, 'tab' => Segment::Ignored, 'open' => false],
        ];
    }
}
