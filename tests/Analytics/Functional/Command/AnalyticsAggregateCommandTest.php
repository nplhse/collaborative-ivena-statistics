<?php

declare(strict_types=1);

namespace App\Tests\Analytics\Functional\Command;

use App\Analytics\Application\Service\AnalyticsDailyAggregationService;
use App\Analytics\Domain\Entity\AnalyticsRequest;
use App\Analytics\Domain\Enum\BrowserFamily;
use App\Analytics\Domain\Enum\DeviceType;
use App\Analytics\Domain\Enum\FeatureArea;
use App\Analytics\Infrastructure\Repository\AnalyticsRequestRepository;
use App\Analytics\UI\Console\Command\AnalyticsAggregateCommand;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Options, exit codes and output of the command. What the aggregation and the cleanup write is tested in
 * AnalyticsDailyAggregationServiceTest and AnalyticsRawRetentionServiceTest. Today is 19.11.2026 (Berlin), the
 * retention cutoff is 20.10.2026.
 */
final class AnalyticsAggregateCommandTest extends DatabaseKernelTestCase
{
    use ClockSensitiveTrait;

    private CommandTester $tester;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        self::mockTime('2026-11-19 10:00:00');
        $this->tester = new CommandTester(self::getContainer()->get(AnalyticsAggregateCommand::class));
    }

    public function testAggregatesTheGivenDateAndNamesDaysWithUnclassifiedRequests(): void
    {
        $this->saveRequest('2026-05-10 14:00:00');

        $this->tester->execute(['--from' => '2026-05-10', '--to' => '2026-05-10', '--no-cleanup' => true, '--apply' => true]);

        $this->tester->assertCommandIsSuccessful();
        self::assertStringContainsString(
            'Analytics aggregation finished: 3 aggregate row(s) written from 1 request(s); 1 of 1 day(s) with data (2026-05-10). 1 day(s) have requests recorded before the counted-access flag existed and got no access counts',
            $this->display(),
        );
    }

    public function testAggregatesTheLastDaysUpToYesterday(): void
    {
        $this->tester->execute(['--days' => '2', '--no-cleanup' => true, '--apply' => true]);

        $this->tester->assertCommandIsSuccessful();
        self::assertStringContainsString('0 of 2 day(s) with data (2026-11-17 … 2026-11-18). No raw analytics rows in the selected period.', $this->display());
    }

    public function testNamesAggregatedDaysWithoutRawRowsThatWereKept(): void
    {
        $this->saveRequest('2026-10-10 10:00:00');
        self::getContainer()->get(AnalyticsDailyAggregationService::class)->aggregateForDate(new \DateTimeImmutable('2026-10-10'));
        self::getContainer()->get(Connection::class)->executeStatement('DELETE FROM analytics_request');

        $this->tester->execute(['--from' => '2026-10-10', '--to' => '2026-10-10', '--no-cleanup' => true, '--apply' => true]);

        $this->tester->assertCommandIsSuccessful();
        self::assertStringContainsString('1 already aggregated day(s) without raw rows kept unchanged.', $this->display());
        self::assertStringNotContainsString('No raw analytics rows', $this->display());
    }

    public function testCleanupOnlyReportsTheDeletedRawRows(): void
    {
        $this->saveRequest('2026-10-10 10:00:00');
        self::getContainer()->get(AnalyticsDailyAggregationService::class)->aggregateForDate(new \DateTimeImmutable('2026-10-10'));

        $this->tester->execute(['--cleanup-only' => true, '--apply' => true]);

        $this->tester->assertCommandIsSuccessful();
        self::assertStringContainsString('Raw retention deleted 1 request(s) across 1 aggregated day(s) older than 30 day(s).', $this->display());
        self::assertStringNotContainsString('Analytics aggregation finished', $this->display());
    }

    public function testWithoutApplyAggregationAndCleanupAreOnlyPreviewed(): void
    {
        $this->saveRequest('2026-11-18 10:00:00');

        $this->tester->execute(['--from' => '2026-11-18', '--to' => '2026-11-18']);

        $this->tester->assertCommandIsSuccessful();
        self::assertStringContainsString('Dry run: would aggregate 1 day(s) (2026-11-18) into daily statistics', $this->display());
        // The note wraps before "older than 30 day(s)".
        self::assertStringContainsString('Raw retention would delete 0 request(s) across 0 aggregated day(s)', $this->display());
        self::assertStringContainsString('Re-run with --apply', $this->display());
        self::assertStringNotContainsString('Analytics aggregation finished', $this->display());
        self::assertSame(0, (int) self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM analytics_aggregation_run'));
    }

    /**
     * @param array<string, string|bool> $options
     */
    #[DataProvider('provideInvalidOptions')]
    public function testRejectsInvalidOptions(array $options, string $message): void
    {
        $exitCode = $this->tester->execute($options);

        self::assertSame(Command::INVALID, $exitCode);
        self::assertStringContainsString($message, $this->display());
    }

    /**
     * @return iterable<string, array{0: array<string, string|bool>, 1: string}>
     */
    public static function provideInvalidOptions(): iterable
    {
        yield 'no date' => [['--from' => 'not-a-date'], 'Invalid --from "not-a-date". Expected format YYYY-MM-DD.'];
        yield 'zero days' => [['--days' => '0', '--no-cleanup' => true], 'The --days option must be between 1 and 366.'];
        yield 'cleanup only with a date' => [['--cleanup-only' => true, '--from' => '2026-05-10'], 'The --cleanup-only option cannot be combined with --from, --to or --days.'];
        yield 'cleanup only without cleanup' => [['--cleanup-only' => true, '--no-cleanup' => true], 'The --cleanup-only and --no-cleanup options cannot be combined.'];
    }

    /**
     * The output wraps at the console width; compare without line breaks.
     */
    private function display(): string
    {
        return (string) preg_replace('/\s+/', ' ', $this->tester->getDisplay());
    }

    private function saveRequest(string $berlinTime): void
    {
        self::getContainer()->get(AnalyticsRequestRepository::class)->save(new AnalyticsRequest(
            occurredAt: new \DateTimeImmutable($berlinTime, new \DateTimeZone('Europe/Berlin')),
            routeName: 'app_default',
            featureArea: FeatureArea::Home,
            httpStatus: 200,
            isAuthenticated: false,
            userRole: null,
            analyticsUserKey: null,
            visitorKey: null,
            sessionKey: null,
            browserFamily: BrowserFamily::Safari,
            deviceType: DeviceType::Mobile,
        ));
    }
}
