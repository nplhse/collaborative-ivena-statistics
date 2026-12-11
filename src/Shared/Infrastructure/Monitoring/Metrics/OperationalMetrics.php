<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Monitoring\Metrics;

use App\Shared\Infrastructure\Monitoring\Sentry\SentryMonitoringSettings;
use Psr\Log\LoggerInterface;
use Sentry\Unit;

/**
 * Sends operational counters and distributions to Sentry (`\Sentry\traceMetrics()`, #974). Only metrics of the
 * MetricCatalog are sent, with their attributes reduced to the closed value lists of the catalog.
 *
 * Telemetry never changes behaviour: without Sentry (`SENTRY_DSN` empty) nothing happens, an unknown metric is
 * skipped, and an exception of the SDK is logged at debug level and swallowed.
 */
final readonly class OperationalMetrics
{
    /** @var \Closure(string, string, int|float, array<string, string>, ?Unit): void */
    private \Closure $emit;

    /**
     * @param (\Closure(string, string, int|float, array<string, string>, ?Unit): void)|null $emit replaces the SDK in tests
     *
     * @psalm-suppress PossiblyUnusedMethod Autowired.
     */
    public function __construct(
        private SentryMonitoringSettings $monitoring,
        private LoggerInterface $logger,
        ?\Closure $emit = null,
    ) {
        $this->emit = $emit ?? $this->sendToSentry(...);
    }

    /**
     * @param array<string, string|\BackedEnum|bool> $attributes
     */
    public function count(string $name, array $attributes = [], int $value = 1): void
    {
        $this->emit(MetricDefinition::COUNTER, $name, $value, $attributes);
    }

    /**
     * @param array<string, string|\BackedEnum|bool> $attributes
     */
    public function distribution(string $name, int|float $value, array $attributes = []): void
    {
        $this->emit(MetricDefinition::DISTRIBUTION, $name, $value, $attributes);
    }

    /**
     * @param MetricDefinition::COUNTER|MetricDefinition::DISTRIBUTION $type
     * @param array<string, string|\BackedEnum|bool>                   $attributes
     */
    private function emit(string $type, string $name, int|float $value, array $attributes): void
    {
        if (!$this->monitoring->isEnabled()) {
            return;
        }

        $definition = MetricCatalog::find($name);
        if (!$definition instanceof MetricDefinition || $definition->type !== $type) {
            $this->logger->debug('sentry.metric.unknown', ['metric' => $name, 'type' => $type]);

            return;
        }

        try {
            $unit = match ($definition->unit) {
                MetricDefinition::UNIT_MILLISECOND => Unit::millisecond(),
                MetricDefinition::UNIT_SECOND => Unit::second(),
                default => null,
            };
            ($this->emit)($type, $name, $value, $definition->boundedAttributes($attributes), $unit);
        } catch (\Throwable $e) {
            $this->logger->debug('sentry.metric.failed', ['metric' => $name, 'exception' => $e::class]);
        }
    }

    /**
     * @param array<string, string> $attributes
     */
    private function sendToSentry(string $type, string $name, int|float $value, array $attributes, ?Unit $unit): void
    {
        if (MetricDefinition::COUNTER === $type) {
            \Sentry\traceMetrics()->count($name, $value, $attributes, $unit);

            return;
        }

        \Sentry\traceMetrics()->distribution($name, $value, $attributes, $unit);
    }
}
