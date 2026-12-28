<?php

declare(strict_types=1);

namespace App\Statistics\CaseFlow\Application\GeographicSegment;

/**
 * The segment that is open on the case flow page and the profile shown for it.
 */
final readonly class GeographicSegmentSelection
{
    public function __construct(
        public ?GeographicSegment $segment,
        public GeographicSegmentProfileDimension $dimension,
    ) {
    }
}
