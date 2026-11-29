<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\Application\Health;

use App\Shared\Application\Health\HealthCheckStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HealthCheckStatusTest extends TestCase
{
    #[DataProvider('pairs')]
    public function testWorstIsTheMoreSevereOfBothStatuses(HealthCheckStatus $status, HealthCheckStatus $other, HealthCheckStatus $expected): void
    {
        $worst = $status->worst($other);

        self::assertSame($expected, $worst);
    }

    /**
     * @return iterable<string, array{HealthCheckStatus, HealthCheckStatus, HealthCheckStatus}>
     */
    public static function pairs(): iterable
    {
        yield 'healthy and healthy' => [HealthCheckStatus::Healthy, HealthCheckStatus::Healthy, HealthCheckStatus::Healthy];
        yield 'healthy and degraded' => [HealthCheckStatus::Healthy, HealthCheckStatus::Degraded, HealthCheckStatus::Degraded];
        yield 'degraded and healthy' => [HealthCheckStatus::Degraded, HealthCheckStatus::Healthy, HealthCheckStatus::Degraded];
        yield 'degraded and unhealthy' => [HealthCheckStatus::Degraded, HealthCheckStatus::Unhealthy, HealthCheckStatus::Unhealthy];
        yield 'unhealthy and degraded' => [HealthCheckStatus::Unhealthy, HealthCheckStatus::Degraded, HealthCheckStatus::Unhealthy];
    }
}
