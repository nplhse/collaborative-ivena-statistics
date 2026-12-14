<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\UI\Console\Command;

use App\Shared\Infrastructure\Maintenance\MaintenanceMode;
use App\Shared\UI\Console\Command\MaintenanceCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class MaintenanceCommandTest extends TestCase
{
    private MaintenanceMode $mode;

    private string $flagFile;

    protected function setUp(): void
    {
        $this->flagFile = sys_get_temp_dir().'/maintenance-command-'.bin2hex(random_bytes(4)).'/enabled';
        $this->mode = new MaintenanceMode($this->flagFile);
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
    }

    public function testOffSwitchesTheModeOff(): void
    {
        $this->mode->enable();
        $tester = $this->tester();

        $exitCode = $tester->execute(['action' => 'off']);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertFalse($this->mode->isEnabled());
        self::assertStringContainsString('Maintenance mode is off.', $tester->getDisplay());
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

    private function tester(): CommandTester
    {
        return new CommandTester(new MaintenanceCommand($this->mode));
    }
}
