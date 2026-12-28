<?php

declare(strict_types=1);

namespace App\Allocation\Application\Contracts;

/**
 * Reads the Doctrine queues that hold work, so catalog maintenance can wait for them (ADR 020, ADR 009).
 */
interface CatalogBusyQueuesReaderInterface
{
    /**
     * Messages waiting or in progress per queue; the failure queue does not count.
     *
     * @return array<string, int>
     */
    public function busyQueues(): array;
}
