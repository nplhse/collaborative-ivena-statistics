<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Monitoring\Health;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;

/**
 * Reads the database state for the health check and the environment check (#2748, ADR 009).
 */
final readonly class DatabaseHealthQuery
{
    private const string FAILED_QUEUE_NAME = 'failed';

    /** @psalm-suppress PossiblyUnusedMethod Symfony autowires this service */
    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * @return string|null null when the database answers, otherwise the error message
     */
    public function ping(): ?string
    {
        try {
            $this->connection->executeQuery('SELECT 1');
        } catch (Exception $exception) {
            return $exception->getMessage();
        }

        return null;
    }

    public function countFailedMessages(): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM messenger_messages WHERE queue_name = :queue',
            ['queue' => self::FAILED_QUEUE_NAME],
        );
    }
}
