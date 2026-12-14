<?php

declare(strict_types=1);

namespace App\Tests\Shared\Functional\Command;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Wiring only: Deployer calls `app:maintenance` by name. On, off, status and invalid actions:
 * `Unit\UI\Console\Command\MaintenanceCommandTest`.
 */
final class MaintenanceCommandTest extends KernelTestCase
{
    public function testTheCommandIsRegisteredUnderItsName(): void
    {
        $tester = new CommandTester(new Application(self::bootKernel())->find('app:maintenance'));

        $exitCode = $tester->execute(['action' => 'status']);

        self::assertSame(Command::SUCCESS, $exitCode);
    }
}
