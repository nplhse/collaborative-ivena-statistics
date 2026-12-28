<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\Infrastructure\HospitalDataRemoval;

use App\Allocation\Application\Event\HospitalDataRemovalFinished;
use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Infrastructure\HospitalDataRemoval\HospitalDataRemovalOutcome;
use App\Allocation\Infrastructure\HospitalDataRemoval\HospitalDataRemovalProgress;
use App\Shared\Infrastructure\Audit\AuditContext;
use App\Shared\Infrastructure\Audit\Entity\AuditEntry;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Clock\MockClock;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * One removal run of hospital 3 in memory: the run row that HospitalDataRemovalProgress writes with SQL, the audit
 * entries the entity manager persists and the events that are dispatched.
 */
trait HospitalDataRemovalRunFakes
{
    private string $runStatus = 'running';

    /** @var array<string, array{status: string, counts?: array<string, int>}> */
    private array $runSteps = [];

    /** @var list<AuditEntry> */
    private array $auditEntries = [];

    /** @var list<HospitalDataRemovalFinished> */
    private array $finishedEvents = [];

    private Hospital $hospital;

    private bool $databaseFails = false;

    private function pendingHospital(): Hospital
    {
        $this->hospital = new Hospital();
        $this->hospital->requestDataRemoval(new \DateTimeImmutable('2026-12-10 12:00:00'));

        return $this->hospital;
    }

    private function entityManager(): EntityManagerInterface
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('isOpen')->willReturn(true);
        $entityManager->method('find')->willReturnCallback(fn (): Hospital => $this->hospital);
        $entityManager->method('persist')->willReturnCallback(function (object $entity): void {
            if ($entity instanceof AuditEntry) {
                $this->auditEntries[] = $entity;
            }
        });

        return $entityManager;
    }

    private function progress(): HospitalDataRemovalProgress
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchOne')->willReturnCallback(
            fn (string $sql): string => str_contains($sql, 'SELECT steps') ? json_encode($this->runSteps, \JSON_THROW_ON_ERROR) : $this->runStatus,
        );
        $connection->method('executeStatement')->willReturnCallback(function (string $sql, array $params): int {
            if ($this->databaseFails) {
                throw new \RuntimeException('Connection lost.');
            }
            if (isset($params['steps'])) {
                /** @var array<string, array{status: string, counts?: array<string, int>}> $steps */
                $steps = json_decode((string) $params['steps'], true, flags: \JSON_THROW_ON_ERROR);
                $this->runSteps = $steps;
            }
            $this->runStatus = (string) $params['status'];

            return 1;
        });

        return new HospitalDataRemovalProgress($connection, new MockClock('2026-12-17 10:00:00'));
    }

    private function outcome(EntityManagerInterface $entityManager, HospitalDataRemovalProgress $progress, ?ManagerRegistry $registry = null): HospitalDataRemovalOutcome
    {
        $events = $this->createStub(EventDispatcherInterface::class);
        $events->method('dispatch')->willReturnCallback(function (object $event): object {
            if ($event instanceof HospitalDataRemovalFinished) {
                $this->finishedEvents[] = $event;
            }

            return $event;
        });

        return new HospitalDataRemovalOutcome(
            $entityManager,
            $registry ?? $this->createStub(ManagerRegistry::class),
            new AuditContext(),
            new MockClock('2026-12-17 10:00:00'),
            $progress,
            $events,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function intentMetadata(AuditEntry $entry): array
    {
        $intentMetadata = $entry->getMetadata()['intent_metadata'] ?? null;
        self::assertIsArray($intentMetadata);

        return $intentMetadata;
    }
}
