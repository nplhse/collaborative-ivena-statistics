<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Monitoring\Metrics;

/**
 * Every operational metric the application sends to Sentry (#974), with its closed attribute values. Alerts and the
 * dashboard in Sentry rely on these names; docs/05-operations/observability-sentry.md#metrics lists them.
 *
 * Attributes never carry an id (user, hospital, import, object), a name, a URL or free text.
 */
final class MetricCatalog
{
    public const string IMPORT_RUNS = 'import.runs';
    public const string IMPORT_RUN_DURATION = 'import.run.duration';

    private const array IMPORT_KINDS = ['allocation', 'closure'];
    private const array IMPORT_OUTCOMES = ['succeeded', 'failed', 'abandoned', 'superseded', 'skipped'];

    /** @var array<string, MetricDefinition>|null */
    private static ?array $definitions = null;

    public static function find(string $name): ?MetricDefinition
    {
        return self::all()[$name] ?? null;
    }

    /**
     * @return array<string, MetricDefinition>
     */
    public static function all(): array
    {
        return self::$definitions ??= self::index([
            new MetricDefinition(self::IMPORT_RUNS, MetricDefinition::COUNTER, [
                'kind' => self::IMPORT_KINDS,
                'outcome' => self::IMPORT_OUTCOMES,
            ]),
            new MetricDefinition(self::IMPORT_RUN_DURATION, MetricDefinition::DISTRIBUTION, [
                'kind' => self::IMPORT_KINDS,
                'outcome' => self::IMPORT_OUTCOMES,
            ], MetricDefinition::UNIT_MILLISECOND),
        ]);
    }

    /**
     * @param list<MetricDefinition> $definitions
     *
     * @return array<string, MetricDefinition>
     */
    private static function index(array $definitions): array
    {
        $indexed = [];
        foreach ($definitions as $definition) {
            $indexed[$definition->name] = $definition;
        }

        return $indexed;
    }
}
