<?php

declare(strict_types=1);

namespace App\Allocation\Infrastructure\Query\ReferenceCatalog;

use App\Allocation\Application\Contracts\CatalogBusyQueuesReaderInterface;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * @psalm-suppress UnusedClass Wired via #[AsAlias] for CatalogBusyQueuesReaderInterface.
 */
#[AsAlias(CatalogBusyQueuesReaderInterface::class)]
final readonly class CatalogBusyQueuesQuery implements CatalogBusyQueuesReaderInterface
{
    private const string FAILED_QUEUE = 'failed';

    /** @psalm-suppress PossiblyUnusedMethod Symfony autowires this service */
    public function __construct(
        private Connection $connection,
    ) {
    }

    #[\Override]
    public function busyQueues(): array
    {
        try {
            /** @var array<string, int|string> $rows */
            $rows = $this->connection->fetchAllKeyValue(
                'SELECT queue_name, COUNT(*) FROM messenger_messages WHERE queue_name <> :failed GROUP BY queue_name ORDER BY queue_name',
                ['failed' => self::FAILED_QUEUE],
            );
        } catch (TableNotFoundException) {
            return [];
        }

        return array_map(static fn (int|string $count): int => (int) $count, $rows);
    }
}
