<?php

declare(strict_types=1);

namespace App\Plugin\Application;

use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * An installed plugin package as the page "Plugins" and `app:plugin:status` show it (ADR 057).
 */
final readonly class InstalledPlugin
{
    /**
     * @param array<string, array{label: TranslatableInterface, identifiers: list<string>}> $components by provider class
     */
    public function __construct(
        public string $name,
        public string $version,
        public string $apiRange,
        public bool $compatible,
        public MigrationCounts $migrations,
        public array $components,
    ) {
    }
}
