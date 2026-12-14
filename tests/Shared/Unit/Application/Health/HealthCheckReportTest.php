<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\Application\Health;

use App\Shared\Application\Health\HealthCheckReport;
use App\Shared\Application\Health\HealthCheckStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HealthCheckReportTest extends TestCase
{
    #[DataProvider('httpStatusCodes')]
    public function testOnlyAnUnhealthyReportAnswersWith503(HealthCheckStatus $status, int $expected): void
    {
        $report = new HealthCheckReport($status, 'v1', []);

        $code = $report->httpStatusCode();

        self::assertSame($expected, $code);
    }

    /**
     * @return iterable<string, array{HealthCheckStatus, int}>
     */
    public static function httpStatusCodes(): iterable
    {
        yield 'healthy' => [HealthCheckStatus::Healthy, 200];
        yield 'degraded' => [HealthCheckStatus::Degraded, 200];
        yield 'unhealthy' => [HealthCheckStatus::Unhealthy, 503];
    }

    public function testThePublicPayloadHasTheDatabaseAndThePublicChecksOnly(): void
    {
        $report = new HealthCheckReport(
            HealthCheckStatus::Degraded,
            'v1',
            ['database' => 'ok', 'messenger_failed' => '3 failed message(s)', 'storage' => 'stale', 'internal' => '42 items'],
            publicCheckKeys: ['storage'],
        );

        $payload = $report->toPublicArray();

        self::assertSame(['status' => 'degraded', 'checks' => ['database' => 'ok', 'storage' => 'stale']], $payload);
    }

    public function testAPublicCheckWithoutAValueIsLeftOut(): void
    {
        $report = new HealthCheckReport(HealthCheckStatus::Healthy, 'v1', ['database' => 'ok'], publicCheckKeys: ['storage']);

        $payload = $report->toPublicArray();

        self::assertSame(['status' => 'healthy', 'checks' => ['database' => 'ok']], $payload);
    }

    public function testTheFullPayloadHasTheVersionAndEveryCheck(): void
    {
        $report = new HealthCheckReport(HealthCheckStatus::Healthy, 'v1', ['database' => 'ok', 'messenger_failed' => 'ok']);

        $payload = $report->toArray();

        self::assertSame(['status' => 'healthy', 'version' => 'v1', 'checks' => ['database' => 'ok', 'messenger_failed' => 'ok']], $payload);
    }

    public function testACheckWithoutAStatusCountsAsHealthy(): void
    {
        $report = new HealthCheckReport(HealthCheckStatus::Degraded, 'v1', [], statuses: ['storage' => HealthCheckStatus::Degraded]);

        $status = $report->statusOf('database');

        self::assertSame(HealthCheckStatus::Healthy, $status);
    }
}
