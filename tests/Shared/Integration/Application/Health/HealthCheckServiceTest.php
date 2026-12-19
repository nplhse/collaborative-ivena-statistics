<?php

declare(strict_types=1);

namespace App\Tests\Shared\Integration\Application\Health;

use App\Shared\Application\Health\HealthCheckContributorInterface;
use App\Shared\Application\Health\HealthCheckResult;
use App\Shared\Application\Health\HealthCheckService;
use App\Shared\Application\Health\HealthCheckStatus;
use App\Shared\Infrastructure\Monitoring\Health\DatabaseHealthQuery;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The service asks the database itself (`SELECT 1`, failed messages), so it runs against the test database. The
 * payload rules of the report are unit tests (`HealthCheckReportTest`, `HealthCheckStatusTest`).
 */
final class HealthCheckServiceTest extends DatabaseKernelTestCase
{
    private const string APP_VERSION = 'v0.0.4-alpha';

    public function testAReachableDatabaseWithoutFailedMessagesIsHealthy(): void
    {
        self::bootKernel();

        $report = $this->service()->check();

        self::assertSame(HealthCheckStatus::Healthy, $report->status);
        self::assertSame(['database' => 'ok', 'messenger_failed' => 'ok'], $report->checks);
        self::assertSame(self::APP_VERSION, $report->version);
        self::assertFalse($report->checksSkipped);
        self::assertTrue($report->wasExecuted('messenger_failed'));
    }

    public function testFailedMessagesMakeTheReportDegraded(): void
    {
        self::bootKernel();
        $this->insertMessages('failed', 3);
        $this->insertMessages('async', 2);

        $report = $this->service()->check();

        self::assertSame(HealthCheckStatus::Degraded, $report->status);
        self::assertSame('3 failed message(s)', $report->checks['messenger_failed']);
    }

    /**
     * A real connection to a port nothing listens on: the first query fails like an unreachable database server.
     */
    public function testAnUnreachableDatabaseIsUnhealthyAndSkipsTheOtherChecks(): void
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

        $report = new HealthCheckService(new DatabaseHealthQuery($unreachable), self::APP_VERSION, [$contributor])->check();

        self::assertSame(HealthCheckStatus::Unhealthy, $report->status);
        self::assertSame(['database' => 'unreachable', 'messenger_failed' => 'skipped'], $report->checks);
        self::assertTrue($report->checksSkipped);
        self::assertTrue($report->wasExecuted('database'));
        self::assertFalse($report->wasExecuted('messenger_failed'));
    }

    /**
     * @param list<HealthCheckStatus> $contributed
     */
    #[DataProvider('aggregations')]
    public function testTheOverallStatusIsTheWorstOfAllChecks(int $failedMessages, array $contributed, HealthCheckStatus $expected): void
    {
        self::bootKernel();
        $this->insertMessages('failed', $failedMessages);
        $contributors = array_map(
            fn (HealthCheckStatus $status): HealthCheckContributorInterface => $this->contributor(new HealthCheckResult('check_'.$status->value, $status, $status->value)),
            $contributed,
        );

        $report = $this->service($contributors)->check();

        self::assertSame($expected, $report->status);
    }

    /**
     * @return iterable<string, array{int, list<HealthCheckStatus>, HealthCheckStatus}>
     */
    public static function aggregations(): iterable
    {
        yield 'no contributors' => [0, [], HealthCheckStatus::Healthy];
        yield 'healthy contributors' => [0, [HealthCheckStatus::Healthy], HealthCheckStatus::Healthy];
        yield 'degraded contributor' => [0, [HealthCheckStatus::Healthy, HealthCheckStatus::Degraded], HealthCheckStatus::Degraded];
        yield 'unhealthy contributor' => [0, [HealthCheckStatus::Unhealthy, HealthCheckStatus::Degraded], HealthCheckStatus::Unhealthy];
        yield 'failed messages, healthy contributor' => [2, [HealthCheckStatus::Healthy], HealthCheckStatus::Degraded];
        yield 'failed messages, unhealthy contributor' => [2, [HealthCheckStatus::Unhealthy], HealthCheckStatus::Unhealthy];
    }

    public function testContributedChecksFollowTheBuiltInOnesAndOnlyPublicOnesArePublic(): void
    {
        self::bootKernel();

        $report = $this->service([
            $this->contributor(new HealthCheckResult('storage', HealthCheckStatus::Degraded, 'stale', public: true)),
            $this->contributor(new HealthCheckResult('internal', HealthCheckStatus::Healthy, '42 items')),
        ])->check();

        self::assertSame(['database' => 'ok', 'messenger_failed' => 'ok', 'storage' => 'stale', 'internal' => '42 items'], $report->checks);
        self::assertSame(['status' => 'degraded', 'checks' => ['database' => 'ok', 'storage' => 'stale']], $report->toPublicArray());
    }

    /**
     * @param list<HealthCheckContributorInterface> $contributors
     */
    private function service(array $contributors = []): HealthCheckService
    {
        return new HealthCheckService(self::getContainer()->get(DatabaseHealthQuery::class), self::APP_VERSION, $contributors);
    }

    private function contributor(HealthCheckResult $result): HealthCheckContributorInterface
    {
        $contributor = $this->createStub(HealthCheckContributorInterface::class);
        $contributor->method('check')->willReturn($result);

        return $contributor;
    }

    private function insertMessages(string $queue, int $count): void
    {
        $connection = self::getContainer()->get(Connection::class);
        for ($i = 0; $i < $count; ++$i) {
            $connection->insert('messenger_messages', [
                'body' => '{}',
                'headers' => '{}',
                'queue_name' => $queue,
                'created_at' => '2026-11-27 10:00:00',
                'available_at' => '2026-11-27 10:00:00',
            ]);
        }
    }
}
