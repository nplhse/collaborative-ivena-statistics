<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\Infrastructure\Monitoring\Metrics;

use App\Shared\Infrastructure\Monitoring\Metrics\ExportMetrics;
use App\Shared\Infrastructure\Monitoring\Metrics\OperationalMetrics;
use App\Shared\Infrastructure\Monitoring\Sentry\SentryMonitoringSettings;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class ExportMetricsTest extends TestCase
{
    /** @var list<array<string, string>> */
    private array $sent = [];

    public function testAStreamCountsAsDeliveredOnceItIsWritten(): void
    {
        $response = $this->exportMetrics()->trackStream(new StreamedResponse(static function (): void {
            echo 'a;b';
        }), ExportMetrics::TOP_LIST);

        self::assertSame([], $this->sent, 'nothing before the stream is sent');
        ob_start();
        $response->sendContent();
        self::assertSame('a;b', ob_get_clean());
        self::assertSame([['export' => 'top_list', 'result' => 'delivered']], $this->sent);
    }

    public function testABrokenStreamCountsAsFailedAndKeepsItsException(): void
    {
        $response = $this->exportMetrics()->trackStream(new StreamedResponse(static function (): never {
            throw new \RuntimeException('disk full');
        }), ExportMetrics::ALLOCATIONS);

        try {
            $response->sendContent();
            self::fail('the exception must reach the caller');
        } catch (\RuntimeException $e) {
            self::assertSame('disk full', $e->getMessage());
        }
        self::assertSame([['export' => 'allocations', 'result' => 'failed']], $this->sent);
    }

    public function testCountsOtherResultsDirectly(): void
    {
        $this->exportMetrics()->count(ExportMetrics::IMPORT_SOURCE_FILE, ExportMetrics::NOT_FOUND);

        self::assertSame([['export' => 'import_source_file', 'result' => 'not_found']], $this->sent);
    }

    private function exportMetrics(): ExportMetrics
    {
        return new ExportMetrics(new OperationalMetrics(
            new SentryMonitoringSettings('https://key@o1.ingest.de.sentry.io/2'),
            new NullLogger(),
            function (string $type, string $name, int|float $value, array $attributes): void {
                $this->sent[] = $attributes;
            },
        ));
    }
}
