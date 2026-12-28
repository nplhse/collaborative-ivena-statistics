<?php

declare(strict_types=1);

namespace App\Tests\Support\Import;

use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\PersistingStoreInterface;
use Symfony\Component\Lock\Store\InMemoryStore;

/** Calls back right after a lock is taken and right before it is released, so a test sees what happens inside it. */
final readonly class ObservedLockStore implements PersistingStoreInterface
{
    private InMemoryStore $store;

    /** @param \Closure(): void $observe */
    public function __construct(private \Closure $observe)
    {
        $this->store = new InMemoryStore();
    }

    #[\Override]
    public function save(Key $key): void
    {
        $this->store->save($key);
        ($this->observe)();
    }

    #[\Override]
    public function delete(Key $key): void
    {
        ($this->observe)();
        $this->store->delete($key);
    }

    #[\Override]
    public function exists(Key $key): bool
    {
        return $this->store->exists($key);
    }

    #[\Override]
    public function putOffExpiration(Key $key, float $ttl): void
    {
        $this->store->putOffExpiration($key, $ttl);
    }
}
