<?php

declare(strict_types=1);

namespace App\Tests\Storage\Unit\Doubles;

use App\Storage\Application\Contract\StorageCapacityAlertStoreInterface;
use App\Tests\Storage\Contract\StorageCapacityAlertStoreContract;
use App\Tests\Support\Storage\InMemoryStorageCapacityAlertStore;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

#[CoversNothing]
final class InMemoryStorageCapacityAlertStoreTest extends TestCase
{
    use StorageCapacityAlertStoreContract;

    private InMemoryStorageCapacityAlertStore $store;

    #[\Override]
    protected function setUp(): void
    {
        $this->store = new InMemoryStorageCapacityAlertStore();
    }

    #[\Override]
    protected function store(): StorageCapacityAlertStoreInterface
    {
        return $this->store;
    }

    #[\Override]
    protected function forgetLoaded(): void
    {
    }
}
