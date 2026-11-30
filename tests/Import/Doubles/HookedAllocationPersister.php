<?php

declare(strict_types=1);

namespace App\Tests\Import\Doubles;

use App\Import\Application\Contracts\AllocationPersisterInterface;

/**
 * Decorates the real persister and runs a hook once after the next flush, when the rows of the chunk are written.
 * A hook that throws reproduces an error that hits a run after it has written rows, such as a deadlock.
 */
final class HookedAllocationPersister implements AllocationPersisterInterface
{
    /** @var (\Closure(): void)|null */
    private ?\Closure $afterNextFlush = null;

    public function __construct(private readonly AllocationPersisterInterface $inner)
    {
    }

    /**
     * @param \Closure(): void $hook
     */
    public function afterNextFlush(\Closure $hook): void
    {
        $this->afterNextFlush = $hook;
    }

    #[\Override]
    public function persist(object $entity): void
    {
        $this->inner->persist($entity);
    }

    #[\Override]
    public function flush(): void
    {
        $this->inner->flush();

        $hook = $this->afterNextFlush;
        $this->afterNextFlush = null;
        if ($hook instanceof \Closure) {
            $hook();
        }
    }

    #[\Override]
    public function clear(): void
    {
        $this->inner->clear();
    }
}
