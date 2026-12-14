<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Monitoring\Metrics;

/**
 * One operational metric (#974): its name, kind, unit and the attributes it may carry, each with the closed list of
 * values it may take. A value outside the list is sent as `other`, an attribute outside the definition is dropped, so
 * no id, name, URL or free text can reach Sentry through a metric.
 */
final readonly class MetricDefinition
{
    public const string COUNTER = 'counter';
    public const string DISTRIBUTION = 'distribution';

    public const string UNIT_NONE = 'none';
    public const string UNIT_MILLISECOND = 'millisecond';
    public const string UNIT_SECOND = 'second';

    /** Sent instead of a value outside an attribute's list. */
    public const string OTHER = 'other';

    /**
     * Instead of a value list: a name defined in code, such as a job name (snake_case letters, no digits, at most 64
     * characters). It cannot hold an id, a number or free text; the set of names is bounded by the code.
     */
    public const string CODE_IDENTIFIER = 'code_identifier';

    private const string CODE_IDENTIFIER_PATTERN = '/^[a-z][a-z_]{0,63}$/';

    /**
     * @param self::COUNTER|self::DISTRIBUTION                  $type
     * @param self::UNIT_*                                      $unit
     * @param array<string, list<string>|self::CODE_IDENTIFIER> $attributes attribute => allowed values
     */
    public function __construct(
        public string $name,
        public string $type,
        public array $attributes = [],
        public string $unit = self::UNIT_NONE,
    ) {
    }

    /**
     * @param array<string, string|\BackedEnum|bool> $attributes
     *
     * @return array<string, string>
     */
    public function boundedAttributes(array $attributes): array
    {
        $bounded = [];
        foreach ($this->attributes as $key => $allowed) {
            if (!\array_key_exists($key, $attributes)) {
                continue;
            }

            $value = $attributes[$key];
            $value = match (true) {
                $value instanceof \BackedEnum => (string) $value->value,
                \is_bool($value) => $value ? 'true' : 'false',
                default => $value,
            };
            $bounded[$key] = $this->isAllowed($value, $allowed) ? $value : self::OTHER;
        }

        return $bounded;
    }

    /**
     * @param list<string>|self::CODE_IDENTIFIER $allowed
     */
    private function isAllowed(string $value, array|string $allowed): bool
    {
        if (self::CODE_IDENTIFIER === $allowed) {
            return 1 === preg_match(self::CODE_IDENTIFIER_PATTERN, $value);
        }

        return \in_array($value, $allowed, true);
    }

    /**
     * Whether an attribute key may stay on a metric of this name when it is sent.
     */
    public function allowsAttribute(string $key): bool
    {
        return \array_key_exists($key, $this->attributes);
    }
}
