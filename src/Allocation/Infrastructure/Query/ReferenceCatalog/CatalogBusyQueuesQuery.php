<?php

declare(strict_types=1);

namespace App\Allocation\Infrastructure\Query\ReferenceCatalog;

use App\Allocation\Application\Contracts\CatalogBusyQueuesReaderInterface;
use App\Shared\Infrastructure\Monitoring\Messenger\MessengerQueueAccess;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(CatalogBusyQueuesReaderInterface::class)]
final readonly class CatalogBusyQueuesQuery implements CatalogBusyQueuesReaderInterface
{
    private const string FAILED_QUEUE = 'failed';

    public function __construct(
        private Connection $connection,
        private MessengerQueueAccess $queueAccess,
    ) {
    }

    #[\Override]
    public function busyQueues(): ?array
    {
        if (!$this->queueAccess->isReadable()) {
            return null;
        }

        try {
            /** @var array<string, int|string> $rows */
            $rows = $this->connection->fetchAllKeyValue(
                'SELECT queue_name, COUNT(*) FROM messenger_messages WHERE queue_name <> :failed GROUP BY queue_name ORDER BY queue_name',
                ['failed' => self::FAILED_QUEUE],
            );
        } catch (TableNotFoundException) {
            // Before the first migration there is no queue yet.
            return [];
        }

        return array_map(static fn (int|string $count): int => (int) $count, $rows);
    }
}
