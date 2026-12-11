<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\Infrastructure\Monitoring\Sentry;

use App\Shared\Infrastructure\Monitoring\Metrics\MetricCatalog;
use App\Shared\Infrastructure\Monitoring\Sentry\SentryBeforeSendMetricCallback;
use PHPUnit\Framework\TestCase;
use Sentry\Metrics\Types\CounterMetric;
use Sentry\Tracing\SpanId;
use Sentry\Tracing\TraceId;

final class SentryBeforeSendMetricCallbackTest extends TestCase
{
    public function testKeepsCatalogedAttributesAndDropsUserAndHost(): void
    {
        $metric = $this->metric(MetricCatalog::SECURITY_LOGIN_FAILED, [
            'reason' => 'throttled',
            'sentry.environment' => 'beta',
            'sentry.release' => '0.4.0',
            'user.id' => '7',
            'user.name' => 'jdoe',
            'user.email' => 'jdoe@example.test',
            'server.address' => 'host.example',
            'hospital_id' => 3,
        ]);

        $sent = new SentryBeforeSendMetricCallback()($metric);

        self::assertNotNull($sent);
        self::assertSame(
            ['reason' => 'throttled', 'sentry.environment' => 'beta', 'sentry.release' => '0.4.0'],
            $sent->getAttributes()->toSimpleArray(),
        );
    }

    public function testDropsMetricsOutsideTheCatalog(): void
    {
        self::assertNull(new SentryBeforeSendMetricCallback()($this->metric('custom.metric', [])));
    }

    /**
     * @param array<string, int|float|string|bool|null> $attributes
     */
    private function metric(string $name, array $attributes): CounterMetric
    {
        return new CounterMetric($name, 1, TraceId::generate(), SpanId::generate(), $attributes, 0.0, null);
    }
}
