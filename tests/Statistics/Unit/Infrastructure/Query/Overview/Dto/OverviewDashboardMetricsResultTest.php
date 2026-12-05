<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\Infrastructure\Query\Overview\Dto;

use App\Statistics\Infrastructure\Query\Overview\Dto\OverviewDashboardMetricsResult;
use PHPUnit\Framework\TestCase;

final class OverviewDashboardMetricsResultTest extends TestCase
{
    public function testEmptyResultHasNoCasesAndNoAverages(): void
    {
        $empty = OverviewDashboardMetricsResult::empty();

        self::assertSame(
            [0, 0, 0, 0, 0, [], [], null, null, []],
            [
                $empty->scopedTotal,
                $empty->withPhysician,
                $empty->resus,
                $empty->nightDaytime,
                $empty->weekend,
                $empty->genderCounts,
                $empty->urgencyCounts,
                $empty->medianAge,
                $empty->meanTransportMinutes,
                $empty->ageGroupCounts,
            ],
        );
    }
}
