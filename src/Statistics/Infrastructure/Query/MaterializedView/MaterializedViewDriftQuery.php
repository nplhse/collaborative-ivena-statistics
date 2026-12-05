<?php

declare(strict_types=1);

namespace App\Statistics\Infrastructure\Query\MaterializedView;

use App\Statistics\Application\Contract\MaterializedViewDriftReaderInterface;
use Doctrine\DBAL\Connection;

/**
 * Compares a materialized view with its own definition in pg_matviews (#578).
 */
final readonly class MaterializedViewDriftQuery implements MaterializedViewDriftReaderInterface
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    #[\Override]
    public function hasDrifted(string $view): bool
    {
        $definition = $this->connection->fetchOne(
            'SELECT definition FROM pg_matviews WHERE schemaname = current_schema() AND matviewname = :view',
            ['view' => $view],
        );
        if (!\is_string($definition) || '' === trim($definition)) {
            return true;
        }
        $query = rtrim(trim($definition), ';');
        // Both directions: rows missing in the view and rows the projection no longer gives.
        $differs = $this->connection->fetchOne(sprintf(
            'SELECT EXISTS ((SELECT * FROM %1$s EXCEPT (%2$s)) UNION ALL ((%2$s) EXCEPT SELECT * FROM %1$s))',
            $view,
            $query,
        ));

        return true === $differs || 't' === $differs || 1 === $differs || '1' === $differs;
    }
}
