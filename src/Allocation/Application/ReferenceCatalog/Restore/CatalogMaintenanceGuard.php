<?php

declare(strict_types=1);

namespace App\Allocation\Application\ReferenceCatalog\Restore;

use App\Allocation\Application\Contracts\CatalogBusyQueuesReaderInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;

/**
 * Keeps catalog maintenance (restore, development reset) away from running work (ADR 020).
 *
 * Both share one lock, so they never run at the same time, and both refuse while the
 * Doctrine queues (ADR 003) hold messages that are waiting or being handled by a worker.
 */
final readonly class CatalogMaintenanceGuard
{
    public const string LOCK = 'reference-catalog-maintenance';

    public function __construct(
        private LockFactory $lockFactory,
        private CatalogBusyQueuesReaderInterface $queues,
    ) {
    }

    /**
     * Returns the held lock, or null when another restore or reset holds it.
     *
     * @phpstan-impure
     */
    public function acquire(): ?LockInterface
    {
        $lock = $this->lockFactory->createLock(self::LOCK, 3600.0);

        return $lock->acquire() ? $lock : null;
    }

    /**
     * Messages waiting or in progress per queue; the failure queue does not count. Null when the queues cannot be
     * read: the caller must refuse then.
     *
     * @return array<string, int>|null
     */
    public function busyQueues(): ?array
    {
        return $this->queues->busyQueues();
    }
}
