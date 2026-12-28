<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\Infrastructure\Query\ReferenceCatalog;

use App\Allocation\Domain\Entity\State;
use App\Allocation\Infrastructure\Query\ReferenceCatalog\ReferenceCatalogEntitiesQuery;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ReferenceCatalogEntitiesQuery::class)]
final class ReferenceCatalogEntitiesQueryTest extends TestCase
{
    public function testReadsACatalogTable(): void
    {
        $state = new State();
        $repository = $this->createStub(EntityRepository::class);
        $repository->method('findAll')->willReturn([$state]);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::once())->method('getRepository')->with(State::class)->willReturn($repository);

        self::assertSame([$state], new ReferenceCatalogEntitiesQuery($entityManager)->findAll(State::class));
    }
}
