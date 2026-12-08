<?php

declare(strict_types=1);

namespace App\Tests\Notification\Functional\Command;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * Wiring only; ranges, messages and exit codes are checked in Unit\UI\Console\Command\ReconcileNotificationsCommandTest.
 */
#[ResetDatabase]
final class ReconcileNotificationsCommandTest extends KernelTestCase
{
    public function testTheCommandRunsWithTheRegisteredReconcilers(): void
    {
        $tester = new CommandTester(new Application(self::bootKernel())->find('app:notification:reconcile'));

        $exitCode = $tester->execute(['--apply' => true]);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertStringContainsString('0 outcome(s)', $tester->getDisplay());
    }
}
