<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Monitoring\Sentry;

use App\Shared\Infrastructure\Monitoring\Metrics\MetricCatalog;
use App\Shared\Infrastructure\Monitoring\Metrics\MetricDefinition;
use Sentry\Metrics\Types\Metric;

/**
 * `before_send_metric` (#974): only metrics of the MetricCatalog leave, and only with their catalogued attributes and
 * the SDK's own `sentry.*` attributes (environment, release, SDK). The SDK adds the user of the scope (`user.id`,
 * `user.name`, `user.email`) and the host (`server.address`) to every metric; both are removed.
 *
 * @psalm-suppress UnusedClass Registered as sentry.callback.before_send_metric.
 */
final readonly class SentryBeforeSendMetricCallback
{
    public function __invoke(Metric $metric): ?Metric
    {
        $definition = MetricCatalog::find($metric->getName());
        if (!$definition instanceof MetricDefinition) {
            return null;
        }

        $attributes = $metric->getAttributes();
        foreach (array_keys($attributes->all()) as $key) {
            if (!str_starts_with($key, 'sentry.') && !$definition->allowsAttribute($key)) {
                $attributes->forget($key);
            }
        }

        return $metric;
    }
}
