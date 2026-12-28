<?php

declare(strict_types=1);

namespace App\Tests\Shared\Integration\UI\Console\Command;

use App\Shared\Application\Health\HealthCheckContributorInterface;
use App\Shared\Application\Health\HealthCheckResult;
use App\Shared\Application\Health\HealthCheckService;
use App\Shared\Application\Health\HealthCheckStatus;
use App\Shared\Infrastructure\Monitoring\Health\DatabaseHealthQuery;
use App\Shared\UI\Console\Command\CheckHealthCommand;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application as KernelApplication;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * `app:check:health` runs the checks of `GET /health` through `HealthCheckService` against the test database. The
 * contributed checks are stubs, so each status and exit code is set by the test.
 */
final class CheckHealthCommandTest extends DatabaseKernelTestCase
{
    private const string APP_VERSION = 'v0.0.4-alpha';

    /**
     * @return iterable<string, array{HealthCheckStatus, int, string}>
     */
    public static function outcomes(): iterable
    {
        yield 'healthy' => [HealthCheckStatus::Healthy, Command::SUCCESS, '[OK] Overall status: healthy'];
        yield 'degraded' => [HealthCheckStatus::Degraded, CheckHealthCommand::EXIT_DEGRADED, '[WARNING] Overall status: degraded'];
        yield 'unhealthy' => [HealthCheckStatus::Unhealthy, CheckHealthCommand::EXIT_UNHEALTHY, '[ERROR] Overall status: unhealthy'];
    }

    #[DataProvider('outcomes')]
    public function testTheExitCodeFollowsTheOverallStatus(HealthCheckStatus $contributed, int $expectedExitCode, string $expectedSummary): void
    {
        self::bootKernel();
        $tester = $this->tester($this->service([new HealthCheckResult('storage', $contributed, 'level '.$contributed->value)]));

        $exitCode = $tester->execute([]);

        self::assertSame($expectedExitCode, $exitCode);
        $display = $this->normalized($tester);
        self::assertStringContainsString('database healthy ok', $display);
        self::assertStringContainsString('messenger_failed healthy ok', $display);
        self::assertStringContainsString('storage '.$contributed->value.' level '.$contributed->value, $display);
        self::assertStringContainsString($expectedSummary.' (version '.self::APP_VERSION.').', $display);
    }

    public function testChecksThatCouldNotRunAreShownAsNotExecuted(): void
    {
        $contributor = $this->createMock(HealthCheckContributorInterface::class);
        $contributor->expects(self::never())->method('check');
        $unreachable = DriverManager::getConnection([
            'driver' => 'pdo_pgsql',
            'host' => '127.0.0.1',
            'port' => 1,
            'user' => 'nobody',
            'dbname' => 'nothing',
        ]);
        $tester = $this->tester(new HealthCheckService(new DatabaseHealthQuery($unreachable), self::APP_VERSION, [$contributor]));

        $exitCode = $tester->execute([]);

        self::assertSame(CheckHealthCommand::EXIT_UNHEALTHY, $exitCode);
        $display = $this->normalized($tester);
        self::assertStringContainsString('database unhealthy unreachable', $display);
        self::assertStringContainsString('messenger_failed not executed skipped', $display);
        self::assertStringContainsString('the other checks were not executed', $display);
    }

    public function testJsonFormatListsEveryCheckWithItsStatus(): void
    {
        self::bootKernel();
        $tester = $this->tester($this->service([new HealthCheckResult('media', HealthCheckStatus::Degraded, 'missing=1 damaged=0')]));

        $exitCode = $tester->execute(['--format' => 'json']);

        self::assertSame(CheckHealthCommand::EXIT_DEGRADED, $exitCode);
        self::assertSame([
            'status' => 'degraded',
            'version' => self::APP_VERSION,
            'checks_skipped' => false,
            'checks' => [
                'database' => ['status' => 'healthy', 'result' => 'ok'],
                'messenger_failed' => ['status' => 'healthy', 'result' => 'ok'],
                'media' => ['status' => 'degraded', 'result' => 'missing=1 damaged=0'],
            ],
        ], json_decode($tester->getDisplay(), true, 512, \JSON_THROW_ON_ERROR));
    }

    public function testAnUnknownFormatIsRejectedBeforeAnyCheckRuns(): void
    {
        $contributor = $this->createMock(HealthCheckContributorInterface::class);
        $contributor->expects(self::never())->method('check');
        self::bootKernel();
        $tester = $this->tester($this->service([], [$contributor]));

        $exitCode = $tester->execute(['--format' => 'xml']);

        self::assertSame(CheckHealthCommand::EXIT_INVALID, $exitCode);
        self::assertStringContainsString('Unknown format "xml"', $tester->getDisplay());
    }

    public function testTheCommandIsRegistered(): void
    {
        self::bootKernel();

        $command = new KernelApplication(self::$kernel)->find('app:check:health');

        self::assertSame('app:check:health', $command->getName());
    }

    /**
     * @param list<HealthCheckResult>               $results
     * @param list<HealthCheckContributorInterface> $extraContributors
     */
    private function service(array $results, array $extraContributors = []): HealthCheckService
    {
        $contributors = array_map(function (HealthCheckResult $result): HealthCheckContributorInterface {
            $contributor = $this->createStub(HealthCheckContributorInterface::class);
            $contributor->method('check')->willReturn($result);

            return $contributor;
        }, $results);

        return new HealthCheckService(self::getContainer()->get(DatabaseHealthQuery::class), self::APP_VERSION, [...$contributors, ...$extraContributors]);
    }

    private function tester(HealthCheckService $service): CommandTester
    {
        return new CommandTester(new Application()->addCommand(new CheckHealthCommand($service)));
    }

    /** Table cells and line breaks collapse to single spaces, so assertions do not depend on column widths. */
    private function normalized(CommandTester $tester): string
    {
        return (string) preg_replace('/[\s|│─┼]+/u', ' ', $tester->getDisplay());
    }
}
