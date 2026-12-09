<?php

declare(strict_types=1);

namespace App\Tests\Storage\Unit\Doubles;

use App\Storage\Application\Contract\StorageMeasurementRepositoryInterface;
use App\Tests\Storage\Contract\StorageMeasurementRepositoryContract;
use App\Tests\Support\Storage\InMemoryStorageMeasurementRepository;
use App\Tests\Support\Storage\StorageMeasurementBuilder;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

#[CoversNothing]
final class InMemoryStorageMeasurementRepositoryTest extends TestCase
{
    use StorageMeasurementRepositoryContract;

    private InMemoryStorageMeasurementRepository $repository;

    #[\Override]
    protected function setUp(): void
    {
        $this->repository = new InMemoryStorageMeasurementRepository();
    }

    public function testKeepsAnIdTheTestSet(): void
    {
        $saved = $this->repository->save(StorageMeasurementBuilder::create(day: '2026-10-25', id: 42));

        self::assertSame(42, $saved->getId());
    }

    public function testGivesTheNextIdAfterOneTheTestSet(): void
    {
        $this->repository->save(StorageMeasurementBuilder::create(day: '2026-10-24', id: 42));

        $saved = $this->repository->save(StorageMeasurementBuilder::create(day: '2026-10-25'));

        self::assertSame(43, $saved->getId());
    }

    #[\Override]
    protected function repository(): StorageMeasurementRepositoryInterface
    {
        return $this->repository;
    }

    #[\Override]
    protected function forgetLoaded(): void
    {
    }
}
