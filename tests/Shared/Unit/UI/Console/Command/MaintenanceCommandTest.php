<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\UI\Console\Command;

use App\Shared\Infrastructure\Maintenance\MaintenanceMode;
use App\Shared\UI\Console\Command\MaintenanceCommand;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class MaintenanceCommandTest extends TestCase
{
    private MaintenanceMode $mode;

    private string $flagFile;

    private TestHandler $logs;

    protected function setUp(): void
    {
        $this->flagFile = sys_get_temp_dir().'/maintenance-command-'.bin2hex(random_bytes(4)).'/enabled';
        $this->mode = new MaintenanceMode($this->flagFile);
        $this->logs = new TestHandler();
    }

    protected function tearDown(): void
    {
        $this->mode->disable();
        @rmdir(\dirname($this->flagFile));
    }

    public function testOnSwitchesTheModeOnAndShowsSinceWhen(): void
    {
        $tester = $this->tester();

        $exitCode = $tester->execute(['action' => 'on']);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertTrue($this->mode->isEnabled());
        self::assertStringContainsString('Maintenance mode is on since', $tester->getDisplay());
        self::assertTrue($this->logs->hasRecord('maintenance.enabled', Level::Warning));
    }

    public function testOnWhileTheModeIsOnLogsNothing(): void
    {
        $this->mode->enable();

        $this->tester()->execute(['action' => 'on']);

        self::assertFalse($this->logs->hasRecords(Level::Warning));
    }

    public function testOffWhileTheModeIsOffLogsNothing(): void
    {
        $this->tester()->execute(['action' => 'off']);

        self::assertFalse($this->logs->hasRecords(Level::Warning));
    }

    public function testOffSwitchesTheModeOffAndLogsSinceWhenItWasOn(): void
    {
        $this->mode->enable();
        touch($this->flagFile, 1_764_150_000);
        $tester = $this->tester();

        $exitCode = $tester->execute(['action' => 'off']);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertFalse($this->mode->isEnabled());
        self::assertStringContainsString('Maintenance mode is off.', $tester->getDisplay());
        self::assertTrue($this->logs->hasRecord(['message' => 'maintenance.disabled', 'context' => ['since' => '2025-11-26T09:40:00+00:00']], Level::Warning));
    }

    public function testWithoutAnActionTheCommandShowsTheStartTimeOfTheMaintenance(): void
    {
        $this->mode->enable();
        touch($this->flagFile, 1_764_150_000);
        $tester = $this->tester();

        $exitCode = $tester->execute([]);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertTrue($this->mode->isEnabled());
        self::assertStringContainsString('Maintenance mode is on since 2025-11-26 09:40:00 UTC', $tester->getDisplay());
    }

    public function testAnUnknownActionIsInvalidAndChangesNothing(): void
    {
        $tester = $this->tester();

        $exitCode = $tester->execute(['action' => 'maybe']);

        self::assertSame(Command::INVALID, $exitCode);
        self::assertFalse($this->mode->isEnabled());
        self::assertStringContainsString('Unknown action "maybe"', $tester->getDisplay());
    }

    public function testReadOnlySwitchesToTheReadOnlyModeAndLogsIt(): void
    {
        $tester = $this->tester();

        $exitCode = $tester->execute(['action' => 'read-only']);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertTrue($this->mode->isReadOnly());
        self::assertStringContainsString('Maintenance mode is on in read-only mode since', $tester->getDisplay());
        self::assertTrue($this->logs->hasRecord('maintenance.read_only_enabled', Level::Warning));
    }

    public function testReadOnlyWhileItIsOnLogsNothing(): void
    {
        $this->mode->enableReadOnly();

        $this->tester()->execute(['action' => 'read-only']);

        self::assertFalse($this->logs->hasRecords(Level::Warning));
    }

    public function testOnSwitchesFromReadOnlyToTheNormalMaintenanceMode(): void
    {
        $this->mode->enableReadOnly();
        $tester = $this->tester();

        $tester->execute(['action' => 'on']);

        self::assertTrue($this->mode->isEnabled());
        self::assertFalse($this->mode->isReadOnly());
        self::assertStringContainsString('Maintenance mode is on since', $tester->getDisplay());
        self::assertTrue($this->logs->hasRecord('maintenance.enabled', Level::Warning));
    }

    public function testOffEndsTheReadOnlyMode(): void
    {
        $this->mode->enableReadOnly();

        $this->tester()->execute(['action' => 'off']);

        self::assertFalse($this->mode->isEnabled());
        self::assertFalse($this->mode->isReadOnly());
    }

    private function tester(): CommandTester
    {
        return new CommandTester(new MaintenanceCommand($this->mode, new Logger('test', [$this->logs])));
    }
}
