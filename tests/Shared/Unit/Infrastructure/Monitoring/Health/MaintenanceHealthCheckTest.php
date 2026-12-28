<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\Infrastructure\Monitoring\Health;

use App\Shared\Application\Health\HealthCheckResult;
use App\Shared\Application\Health\HealthCheckStatus;
use App\Shared\Infrastructure\Maintenance\MaintenanceMode;
use App\Shared\Infrastructure\Monitoring\Health\MaintenanceHealthCheck;
use PHPUnit\Framework\TestCase;

final class MaintenanceHealthCheckTest extends TestCase
{
    private string $flagFile;

    protected function setUp(): void
    {
        $this->flagFile = sys_get_temp_dir().'/maintenance-health-'.bin2hex(random_bytes(4)).'/enabled';
    }

    protected function tearDown(): void
    {
        new MaintenanceMode($this->flagFile)->disable();
        @rmdir(\dirname($this->flagFile));
    }

    public function testAModeThatIsOffIsHealthy(): void
    {
        $check = new MaintenanceHealthCheck(new MaintenanceMode($this->flagFile));

        $result = $check->check();

        self::assertEquals(new HealthCheckResult('maintenance', HealthCheckStatus::Healthy, 'off'), $result);
    }

    public function testAModeThatIsOnDegradesTheHealthButIsNotPublic(): void
    {
        $mode = new MaintenanceMode($this->flagFile);
        $mode->enable();

        $result = new MaintenanceHealthCheck($mode)->check();

        self::assertEquals(new HealthCheckResult('maintenance', HealthCheckStatus::Degraded, 'on'), $result);
        self::assertFalse($result->public);
    }

    public function testTheReadOnlyModeIsNamedInTheValue(): void
    {
        $mode = new MaintenanceMode($this->flagFile);
        $mode->enableReadOnly();

        $result = new MaintenanceHealthCheck($mode)->check();

        self::assertEquals(new HealthCheckResult('maintenance', HealthCheckStatus::Degraded, 'read-only'), $result);
    }
}
