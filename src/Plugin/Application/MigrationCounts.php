<?php

declare(strict_types=1);

namespace App\Plugin\Application;

/**
 * State of the migrations in the namespaces of one plugin (ADR 057, "Migrations and reinstallation").
 */
final readonly class MigrationCounts
{
    public function __construct(
        public int $executed,
        public int $new,
        public int $executedUnavailable,
    ) {
    }

    /**
     * @param list<string> $available versions (class names) of the plugin's migrations that exist in the code
     * @param list<string> $executed  versions of the plugin's namespaces in the migration table
     */
    public static function of(array $available, array $executed): self
    {
        return new self(
            executed: \count(array_intersect($executed, $available)),
            new: \count(array_diff($available, $executed)),
            executedUnavailable: \count(array_diff($executed, $available)),
        );
    }
}
