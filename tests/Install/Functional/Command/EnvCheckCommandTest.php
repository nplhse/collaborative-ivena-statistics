<?php

declare(strict_types=1);

namespace App\Tests\Install\Functional\Command;

use App\Install\UI\Console\Command\EnvCheckCommand;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class EnvCheckCommandTest extends KernelTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        self::bootKernel();
    }

    public function testDevProfilePassesWithWarningsAndDoesNotExposeSecrets(): void
    {
        $tester = $this->createCommandTester();
        $tester->execute([
            '--check-profile' => 'dev',
            '--skip-database' => true,
        ]);

        $tester->assertCommandIsSuccessful();
        $display = $tester->getDisplay();
        self::assertStringContainsString('APP_SECRET', $display);
        self::assertStringContainsString('WARN', $display);
        self::assertStringNotContainsString('ecretf0rt3st', $display);
        self::assertStringNotContainsString('password@', $display);
    }

    /**
     * Which variable fails which profile is the checker's concern (EnvironmentCheckerTest); here the test
     * environment fails the beta profile, which has no Sentry DSN.
     */
    public function testAFailedCheckFailsTheCommand(): void
    {
        $tester = $this->createCommandTester();
        $tester->execute([
            '--check-profile' => 'beta',
            '--skip-database' => true,
        ]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('FAIL', $tester->getDisplay());
    }

    public function testCommandIsRegisteredUnderItsName(): void
    {
        self::assertSame('app:env:check', new Application(self::$kernel)->find('app:env:check')->getName());
    }

    private function createCommandTester(): CommandTester
    {
        /** @var EnvCheckCommand $command */
        $command = self::getContainer()->get(EnvCheckCommand::class);

        return new CommandTester($command);
    }
}
