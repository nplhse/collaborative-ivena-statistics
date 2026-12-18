<?php

declare(strict_types=1);

namespace App\Encounter\Infrastructure\Plugin;

use App\Encounter\Application\Dimension\EncounterDimensionRegistry;
use App\Plugin\Application\PluginComponentProviderInterface;
use Doctrine\DBAL\Connection;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * Encounter schemas on the page "Plugins" (ADR 057): the schemas a plugin registers, and the schemas with imports
 * whose plugin is not installed. The core counts only what it stores itself, the imports (ADR 057, "Plugin states
 * and data").
 */
final readonly class EncounterSchemaComponents implements PluginComponentProviderInterface
{
    /** @psalm-suppress PossiblyUnusedMethod Autowired. */
    public function __construct(
        private EncounterDimensionRegistry $schemas,
        private Connection $connection,
    ) {
    }

    #[\Override]
    public function label(): TranslatableInterface
    {
        return new TranslatableMessage('plugin.components.schemas', domain: 'encounter');
    }

    #[\Override]
    public function componentsIn(string $installPath): array
    {
        $prefix = rtrim($installPath, \DIRECTORY_SEPARATOR).\DIRECTORY_SEPARATOR;

        return array_values(array_filter(
            $this->schemas->schemas(),
            fn (string $schema): bool => str_starts_with((string) realpath((string) new \ReflectionObject($this->schemas->get($schema))->getFileName()), $prefix),
        ));
    }

    #[\Override]
    public function withoutPlugin(): array
    {
        /** @var array<string, int|string> $imports */
        $imports = $this->connection->fetchAllKeyValue(
            'SELECT exchange_schema, COUNT(*) FROM encounter_import GROUP BY exchange_schema ORDER BY exchange_schema',
        );

        $entries = [];
        foreach ($imports as $schema => $count) {
            if (!$this->schemas->has($schema)) {
                $entries[$schema] = new TranslatableMessage('plugin.components.import_count', ['count' => (int) $count], 'encounter');
            }
        }

        return $entries;
    }
}
