<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\Infrastructure\Maintenance;

use App\Shared\Infrastructure\Maintenance\MaintenanceMode;
use PHPUnit\Framework\TestCase;

final class MaintenanceModeTest extends TestCase
{
    private string $flagFile;

    protected function setUp(): void
    {
        $this->flagFile = sys_get_temp_dir().'/maintenance-test-'.bin2hex(random_bytes(4)).'/sub/enabled';
    }

    protected function tearDown(): void
    {
        @unlink($this->flagFile);
        @rmdir(\dirname($this->flagFile));
        @rmdir(\dirname($this->flagFile, 2));
    }

    public function testWithoutTheFlagFileTheModeIsOffAndHasNoStart(): void
    {
        $mode = new MaintenanceMode($this->flagFile);

        $enabled = $mode->isEnabled();

        self::assertFalse($enabled);
        self::assertNull($mode->enabledSince());
    }

    public function testSwitchingOnCreatesTheFlagFileWithItsDirectory(): void
    {
        $mode = new MaintenanceMode($this->flagFile);

        $mode->enable();

        self::assertTrue($mode->isEnabled());
        self::assertFileExists($this->flagFile);
    }

    public function testSwitchingOffRemovesTheFlagFile(): void
    {
        $mode = new MaintenanceMode($this->flagFile);
        $mode->enable();

        $mode->disable();

        self::assertFalse($mode->isEnabled());
        self::assertFileDoesNotExist($this->flagFile);
    }

    public function testSwitchingOffTwiceIsHarmless(): void
    {
        $mode = new MaintenanceMode($this->flagFile);
        $mode->disable();

        $mode->disable();

        self::assertFalse($mode->isEnabled());
    }

    public function testSwitchingOnAgainKeepsTheStartTime(): void
    {
        $mode = new MaintenanceMode($this->flagFile);
        $mode->enable();
        touch($this->flagFile, 1_764_150_000);

        $mode->enable();

        self::assertSame(1_764_150_000, $mode->enabledSince()?->getTimestamp());
    }
}
