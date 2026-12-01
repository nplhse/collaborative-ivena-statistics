<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\Application\Overview;

use App\Statistics\Application\Overview\OverviewPopulationProfileFactory;
use App\Statistics\Infrastructure\Query\Overview\Dto\OverviewDashboardMetricsResult;
use PHPUnit\Framework\TestCase;

final class OverviewPopulationProfileFactoryTest extends TestCase
{
    public function testAgeSharesLeaveOutCasesWithoutAge(): void
    {
        // #1795: 10 cases, 1 without age; 3 of the 9 with an age are 80–89 → 33.3 %, not 30 %.
        $metrics = new OverviewDashboardMetricsResult(
            10, 0, 0, 0, 0, 0, 0, 0, 0, 0, [], [], 0, 0, 60.0, null,
            ['50_59' => 6, '80_89' => 3, 'unknown' => 1],
        );

        $rows = new OverviewPopulationProfileFactory()->build($metrics)['age'];

        self::assertSame(
            [['stats.benchmark.age_group.50_59', 6, 66.7], ['stats.benchmark.age_group.80_89', 3, 33.3]],
            array_map(static fn (\App\Statistics\Application\Overview\Dto\OverviewDistributionRow $row): array => [$row->labelTranslationKey, $row->count, $row->percent], $rows),
        );
    }
}
