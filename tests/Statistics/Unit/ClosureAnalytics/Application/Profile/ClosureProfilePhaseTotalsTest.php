<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\ClosureAnalytics\Application\Profile;

use App\Statistics\ClosureAnalytics\Application\Profile\ClosureProfilePhaseTotals;
use PHPUnit\Framework\TestCase;

final class ClosureProfilePhaseTotalsTest extends TestCase
{
    public function testTheRateDeviationComparesMeans(): void
    {
        // Mean observed 0.40 per hour against mean expected 0.51: −0.11 (#1020: it used the medians).
        self::assertEqualsWithDelta(-0.11, $this->totals(0.40, 0.51, 10.0, 10.0)->rateDeviation(), 0.0001);
    }

    public function testOppositeSignsAreFlagged(): void
    {
        // −0.11 per hour with every event weighted the same, +17.2 in the deduplicated total: long closures carry
        // more volume than short ones.
        self::assertTrue($this->totals(0.40, 0.51, 120.2, 103.0)->deviationsDisagree());
    }

    public function testSameSignsOrAMissingDeviationAreNotFlagged(): void
    {
        self::assertFalse($this->totals(0.40, 0.51, 90.0, 103.0)->deviationsDisagree());
        self::assertFalse($this->totals(0.51, 0.51, 120.2, 103.0)->deviationsDisagree());
        self::assertFalse($this->totals(null, 0.51, 120.2, 103.0)->deviationsDisagree());
        self::assertFalse($this->totals(0.40, 0.51, null, 103.0)->deviationsDisagree());
    }

    private function totals(?float $observedMean, ?float $expectedMean, ?float $dedupedObserved, ?float $dedupedExpected): ClosureProfilePhaseTotals
    {
        return new ClosureProfilePhaseTotals(12, $observedMean, $expectedMean, $dedupedObserved, $dedupedExpected, false, false);
    }
}
