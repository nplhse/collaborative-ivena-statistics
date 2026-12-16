<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\Infrastructure\Monitoring\Sentry;

use App\Shared\Infrastructure\Monitoring\Sentry\SentryEventScrubber;
use App\Shared\Infrastructure\Monitoring\Sentry\SentryJobRunFilter;
use App\Shared\Infrastructure\Monitoring\Sentry\SentryLogScrubber;
use App\Statistics\ClosureAnalytics\Infrastructure\Monitoring\ClosureRebuildSentryProfile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sentry\Logs\Log;
use Sentry\Logs\LogLevel;

final class SentryLogScrubberTest extends TestCase
{
    private SentryLogScrubber $scrubber;

    #[\Override]
    protected function setUp(): void
    {
        $this->scrubber = new SentryLogScrubber(new SentryEventScrubber(), new SentryJobRunFilter([new ClosureRebuildSentryProfile()]));
    }

    public function testAllowsImportSummary(): void
    {
        $log = $this->createLog('import.summary', ['total' => 10, 'ok' => 9, 'rejected' => 1]);

        self::assertInstanceOf(Log::class, $this->scrubber->scrubLog($log));
    }

    public function testSendsOverdueUploadCyclesWithTheirNumbers(): void
    {
        $log = $this->createLog('import.cycle_overdue', ['hospital_id' => 12, 'days_since_last_import' => 120, 'expected_cycle_days' => 31]);

        $scrubbed = $this->scrubber->scrubLog($log);
        self::assertInstanceOf(Log::class, $scrubbed);
        self::assertSame(
            ['hospital_id' => 12, 'days_since_last_import' => 120, 'expected_cycle_days' => 31],
            array_intersect_key($scrubbed->attributes()->toSimpleArray(), ['hospital_id' => 0, 'days_since_last_import' => 0, 'expected_cycle_days' => 0]),
        );
    }

    public function testSendsRowsOfOtherHospitalsWithIdsAndCounts(): void
    {
        $attributes = ['id' => 7, 'hospital_id' => 1, 'other_hospitals' => '2:240', 'other_hospital_records' => 240, 'unknown_names' => 1, 'unknown_name_records' => 3];
        $log = $this->createLog('import.allocation.other_hospital_rows', $attributes);

        $scrubbed = $this->scrubber->scrubLog($log);
        self::assertInstanceOf(Log::class, $scrubbed);
        self::assertSame($attributes, array_intersect_key($scrubbed->attributes()->toSimpleArray(), $attributes));
    }

    public function testDropsRowRejectLogs(): void
    {
        $log = $this->createLog('reject.row_rejected', ['line' => 12, 'messages' => ['invalid']]);

        self::assertNull($this->scrubber->scrubLog($log));
    }

    public function testDropsUnknownImportInfoLogs(): void
    {
        $log = $this->createLog('import.debug.step', ['import_id' => 42]);

        self::assertNull($this->scrubber->scrubLog($log));
    }

    public function testAllowsMainChannelWarningLogs(): void
    {
        $log = $this->createLog('upload.failed', ['reason' => 'disk full']);

        self::assertInstanceOf(Log::class, $this->scrubber->scrubLog($log));
    }

    public function testScrubsSensitiveAttributes(): void
    {
        $log = $this->createLog('import.failed.precondition', [
            'import_id' => 7,
            'reason' => '/var/imports/secret.csv missing',
            'path' => '/var/imports/secret.csv',
        ]);

        $scrubbed = $this->scrubber->scrubLog($log);
        self::assertInstanceOf(Log::class, $scrubbed);

        $attributes = $scrubbed->attributes()->toSimpleArray();
        self::assertSame(7, $attributes['import_id']);
        self::assertSame('[Filtered]', $attributes['path']);
        self::assertSame('[Filtered]', $attributes['reason']);
    }

    public function testDropsClosureRowRejectLogs(): void
    {
        $log = $this->createLog('closure.reject.row_rejected', ['line' => 12, 'department' => 'Kardiologie']);

        self::assertNull($this->scrubber->scrubLog($log));
    }

    public function testSendsTheClosureImportSummaryInsteadOfOneLogPerRow(): void
    {
        $log = $this->createLog('closure.import.summary', ['total' => 120, 'ok' => 117, 'rejected' => 3]);

        $scrubbed = $this->scrubber->scrubLog($log);

        self::assertInstanceOf(Log::class, $scrubbed);
        $attributes = $scrubbed->attributes()->toSimpleArray();
        self::assertSame(120, $attributes['total']);
        self::assertSame(117, $attributes['ok']);
        self::assertSame(3, $attributes['rejected']);
    }

    #[DataProvider('failedSignInLogs')]
    public function testFailedSignInsAreNotSent(string $message): void
    {
        $log = $this->createLog($message, ['username_hash' => 'abc123', 'ip' => '192.0.2.7', 'user_agent' => 'Mozilla/5.0']);

        $scrubbed = $this->scrubber->scrubLog($log);

        self::assertNull($scrubbed);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function failedSignInLogs(): iterable
    {
        yield 'login failure' => ['security.login.failure'];
        yield 'login link rate limited' => ['security.login_link.rate_limited'];
    }

    public function testIpAndUserAgentAreFilteredInOtherLogs(): void
    {
        $log = $this->createLog('upload.failed', ['ip' => '192.0.2.7', 'user_agent' => 'Mozilla/5.0', 'import_id' => 7]);

        $scrubbed = $this->scrubber->scrubLog($log);
        self::assertInstanceOf(Log::class, $scrubbed);

        $attributes = $scrubbed->attributes()->toSimpleArray();
        self::assertSame('[Filtered]', $attributes['ip']);
        self::assertSame('[Filtered]', $attributes['user_agent']);
        self::assertSame(7, $attributes['import_id']);
    }

    public function testDatabaseValuesAreRemovedFromBodyAndAttributes(): void
    {
        $error = "SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key value\nDETAIL:  Key (email)=(someone@example.test) already exists.";
        $log = $this->createLog('Refresh failed: '.$error, ['message' => $error, 'exception' => 'UniqueConstraintViolationException']);

        $scrubbed = $this->scrubber->scrubLog($log);
        self::assertInstanceOf(Log::class, $scrubbed);

        self::assertStringNotContainsString('someone@example.test', $scrubbed->getBody());
        self::assertStringNotContainsString('someone@example.test', (string) $scrubbed->attributes()->toSimpleArray()['message']);
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function createLog(string $message, array $attributes): Log
    {
        $log = new Log(
            1764237600.0,
            'trace-id',
            LogLevel::info(),
            $message,
        );

        foreach ($attributes as $key => $value) {
            $log->setAttribute((string) $key, $value);
        }

        return $log;
    }
}
