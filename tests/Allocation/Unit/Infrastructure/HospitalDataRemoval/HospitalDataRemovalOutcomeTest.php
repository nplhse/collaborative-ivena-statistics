<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\Infrastructure\HospitalDataRemoval;

use App\Allocation\Application\HospitalDataRemoval\RemoveHospitalDataMessage;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use PHPUnit\Framework\TestCase;

/**
 * A failed participant can close the entity manager; the outcome of the run is still written (#2693).
 */
final class HospitalDataRemovalOutcomeTest extends TestCase
{
    use HospitalDataRemovalRunFakes;

    protected function setUp(): void
    {
        $this->pendingHospital();
        $this->runSteps = ['imports' => ['status' => 'failed']];
    }

    public function testAClosedEntityManagerIsReplacedBeforeTheFailureIsRecorded(): void
    {
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('resetManager')->willReturn($this->entityManager());

        $recorded = $this->outcome($this->closedEntityManager(), $this->progress(), $registry)->failed(new RemoveHospitalDataMessage(3, 7, 42));

        self::assertTrue($recorded);
        self::assertSame('failed', $this->runStatus);
        self::assertCount(1, $this->auditEntries);
        self::assertCount(1, $this->finishedEvents);
    }

    public function testARegistryWithoutAnEntityManagerIsAnError(): void
    {
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('resetManager')->willReturn($this->createStub(ObjectManager::class));

        $this->expectException(\LogicException::class);

        $this->outcome($this->closedEntityManager(), $this->progress(), $registry)->failed(new RemoveHospitalDataMessage(3, 7, 42));
    }

    private function closedEntityManager(): EntityManagerInterface
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('isOpen')->willReturn(false);

        return $entityManager;
    }
}
