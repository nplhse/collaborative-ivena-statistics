<?php

declare(strict_types=1);

namespace App\Tests\Shared\Integration\UI\Console\Command;

use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\MciCaseFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Shared\Application\PublicId\PublicIdBackfillExitCode;
use App\Shared\Application\PublicId\PublicIdBackfillService;
use App\Shared\UI\Console\Command\BackfillPublicIdsCommand;
use App\Tests\Shared\Doubles\SteppingClock;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresFunction;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Exit codes and output of the backfill command. The service writes with SQL, so the command runs with the real
 * service on the test database; the tables are chosen so that the fixture stays small (`mci_case`).
 */
final class BackfillPublicIdsCommandTest extends DatabaseKernelTestCase
{
    public function testADryRunReportsWhatItWouldUpdateAndSucceeds(): void
    {
        self::bootKernel();
        $this->createMciCasesWithoutPublicId(2);
        $tester = new CommandTester($this->command());

        $exitCode = $tester->execute(['--dry-run' => true, '--table' => ['mci_case']]);

        self::assertSame(PublicIdBackfillExitCode::SUCCESS, $exitCode);
        self::assertStringContainsString('Would update', $tester->getDisplay());
        self::assertStringContainsString('Dry run finished', $tester->getDisplay());
    }

    public function testACompletedBackfillSucceeds(): void
    {
        self::bootKernel();
        $this->createMciCasesWithoutPublicId(2);
        $tester = new CommandTester($this->command());

        $exitCode = $tester->execute(['--table' => ['mci_case']]);

        self::assertSame(PublicIdBackfillExitCode::SUCCESS, $exitCode);
        self::assertStringContainsString('Backfill finished in', $tester->getDisplay());
    }

    /**
     * Limit 1 s, one row per batch, every clock read of the service 0.6 s later: one of the two rows is left.
     */
    public function testABackfillPausedByTheRuntimeLimitReportsMoreWork(): void
    {
        self::bootKernel();
        $this->createMciCasesWithoutPublicId(2);
        $tester = new CommandTester($this->command(new SteppingClock(0.6)));

        $exitCode = $tester->execute(['--table' => ['mci_case'], '--batch-size' => 1, '--max-runtime' => 1]);

        self::assertSame(PublicIdBackfillExitCode::MORE_WORK, $exitCode);
        self::assertStringContainsString('Backfill paused after', $tester->getDisplay());
    }

    /**
     * The service clock sends the signal on its first read, which happens inside the run, after the command has
     * prepared the run control; the stop then takes effect before the first batch.
     */
    #[DataProvider('signals')]
    public function testASignalDuringTheRunInterruptsItAndReportsMoreWork(int $signal): void
    {
        self::bootKernel();
        $this->createMciCasesWithoutPublicId(1);
        $holder = new class {
            public ?BackfillPublicIdsCommand $command = null;
        };
        $clock = new SteppingClock(0.1, onRead: static function (int $read) use ($holder, $signal): void {
            if (1 === $read) {
                $holder->command?->handleSignal($signal);
            }
        });
        $holder->command = $this->command($clock);
        $tester = new CommandTester($holder->command);

        $exitCode = $tester->execute(['--table' => ['mci_case']]);

        self::assertSame(PublicIdBackfillExitCode::MORE_WORK, $exitCode);
        self::assertStringContainsString(sprintf('Interrupted by signal %d', $signal), $tester->getDisplay());
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function signals(): iterable
    {
        yield 'SIGINT' => [\SIGINT];
        yield 'SIGTERM' => [\SIGTERM];
    }

    public function testHandlingASignalLetsTheCommandFinishItsCurrentStep(): void
    {
        self::bootKernel();

        $result = $this->command()->handleSignal(\SIGTERM);

        self::assertFalse($result);
    }

    public function testAnUnknownTableIsACriticalFailure(): void
    {
        self::bootKernel();
        $tester = new CommandTester($this->command());

        $exitCode = $tester->execute(['--table' => ['unknown_table']]);

        self::assertSame(PublicIdBackfillExitCode::CRITICAL, $exitCode);
        self::assertStringContainsString('Unknown table(s)', $tester->getDisplay());
    }

    #[RequiresFunction('pcntl_signal')]
    public function testTheCommandListensToInterruptAndTerminate(): void
    {
        self::bootKernel();

        $signals = $this->command()->getSubscribedSignals();

        self::assertSame([\SIGINT, \SIGTERM], $signals);
    }

    private function command(?ClockInterface $serviceClock = null): BackfillPublicIdsCommand
    {
        $connection = self::getContainer()->get(Connection::class);
        $clock = new MockClock('2026-11-27 10:00:00');

        return new BackfillPublicIdsCommand(new PublicIdBackfillService($connection, $serviceClock ?? $clock), $clock);
    }

    private function createMciCasesWithoutPublicId(int $count): void
    {
        DispatchAreaFactory::createOne(['state' => StateFactory::createOne()]);
        HospitalFactory::createOne();
        ImportFactory::createOne();
        MciCaseFactory::createMany($count);
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE mci_case SET public_id = NULL');
    }
}
