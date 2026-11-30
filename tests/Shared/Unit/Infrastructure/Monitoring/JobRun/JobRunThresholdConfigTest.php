<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\Infrastructure\Monitoring\JobRun;

use App\Shared\Infrastructure\Monitoring\JobRun\JobRunThresholdConfig;
use App\Shared\Infrastructure\Monitoring\JobRun\JobRunThresholds;
use PHPUnit\Framework\TestCase;

final class JobRunThresholdConfigTest extends TestCase
{
    public function testConvertsMegabytesToBytes(): void
    {
        $config = new JobRunThresholdConfig([
            'closure_rebuild' => ['slow_seconds' => 1800, 'long_seconds' => null, 'memory_mb' => 200],
        ]);

        $thresholds = $config->for('closure_rebuild');

        self::assertEquals(new JobRunThresholds(1800, null, 200 * 1024 * 1024), $thresholds);
    }

    public function testUnconfiguredJobsHaveNoLimits(): void
    {
        $config = new JobRunThresholdConfig([
            'closure_rebuild' => ['slow_seconds' => 1800, 'long_seconds' => null, 'memory_mb' => 200],
        ]);

        $thresholds = $config->for('allocation_import');

        self::assertEquals(new JobRunThresholds(), $thresholds);
    }
}
