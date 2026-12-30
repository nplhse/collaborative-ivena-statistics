<?php

declare(strict_types=1);

namespace App\Install\Infrastructure\Query;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\ConnectionException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * What the database holds before sample data or a reset replaces it (ADR 061).
 */
final readonly class ExistingInstallationQuery
{
    public function __construct(
        private Connection $connection,
        #[Autowire(param: 'kernel.environment')]
        private string $environment,
    ) {
    }

    /**
     * A missing database counts as a first installation. Wrong credentials do too: the next step, which creates the
     * database, reports them.
     */
    public function exists(): bool
    {
        return $this->hasTable('doctrine_migration_versions');
    }

    /**
     * Real imports are never deleted, not even with an approval. The demo is the exception: every file uploaded in a
     * presentation counts as real, and DemoEnvironmentGuard allows only a local demo database there.
     */
    public function hasProtectedImports(): bool
    {
        // Every generator marks its imports with a path below "synthetic/", see SyntheticImportMarker.
        return 'demo' !== $this->environment
            && $this->hasTable('import')
            && (bool) $this->connection->fetchOne("SELECT EXISTS (SELECT 1 FROM import WHERE file_path IS NULL OR file_path NOT LIKE 'synthetic/%')");
    }

    private function hasTable(string $table): bool
    {
        try {
            return $this->connection->createSchemaManager()->tablesExist([$table]);
        } catch (ConnectionException) {
            return false;
        }
    }
}
