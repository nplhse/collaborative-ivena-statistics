<?php

declare(strict_types=1);

namespace App\Admin\Infrastructure\Query;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;

/**
 * Server facts for the system diagnostics page (#2666). Reads settings only, never connection parameters.
 */
final readonly class DatabaseDiagnosticsQuery
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * @return array{version: string, time_zone: string, encoding: string, epoch: float}|null null when the database
     *                                                                                        cannot be reached
     */
    public function serverFacts(): ?array
    {
        try {
            /** @var array{version: string, time_zone: string, encoding: string, epoch: numeric-string}|false $row */
            $row = $this->connection->fetchAssociative(<<<'SQL'
                SELECT current_setting('server_version') AS version,
                       current_setting('TimeZone') AS time_zone,
                       current_setting('server_encoding') AS encoding,
                       EXTRACT(EPOCH FROM clock_timestamp())::text AS epoch
                SQL);
        } catch (Exception) {
            return null;
        }
        \assert(false !== $row, 'a SELECT without FROM returns one row');

        return [
            'version' => $row['version'],
            'time_zone' => $row['time_zone'],
            'encoding' => $row['encoding'],
            'epoch' => (float) $row['epoch'],
        ];
    }
}
