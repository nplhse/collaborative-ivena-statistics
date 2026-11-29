<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Support;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Shared\Infrastructure\Audit\AuditContext;
use App\Shared\Infrastructure\Audit\Entity\AuditEntry;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Hospitals without participating_since and the history the backfill reads (audit entries, imports).
 * Needs a booted kernel.
 */
trait SeedsParticipatingSinceHistory
{
    private function participatingHospitalWithoutSince(string $name): Hospital
    {
        $auditContext = self::getContainer()->get(AuditContext::class);
        $auditContext->pushSuppressedEntityAudit([Hospital::class]);
        try {
            $hospital = HospitalFactory::createOne(['name' => $name, 'isParticipating' => true]);
        } finally {
            $auditContext->popSuppressedEntityAudit();
        }

        $this->clearParticipatingSince((int) $hospital->getId());

        return $hospital;
    }

    /**
     * @param array<string, array{old: mixed, new: mixed}> $changes
     */
    private function hospitalAudit(Hospital $hospital, string $action, array $changes, string $occurredAt): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist(new AuditEntry(
            new \DateTimeImmutable($occurredAt),
            'backfill-test-'.$hospital->getId(),
            null,
            'cli',
            $action,
            Hospital::class,
            (string) $hospital->getId(),
            $changes,
            null,
        ));
        $em->flush();
    }

    private function clearParticipatingSince(int $hospitalId): void
    {
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE hospital SET participating_since = NULL WHERE id = :id', ['id' => $hospitalId]);
    }

    /** participating_since as stored, formatted as Y-m-d H:i:s. */
    private function storedParticipatingSince(Hospital $hospital): ?string
    {
        $value = self::getContainer()->get(Connection::class)->fetchOne('SELECT participating_since FROM hospital WHERE id = :id', ['id' => $hospital->getId()]);

        return null === $value || false === $value ? null : new \DateTimeImmutable((string) $value)->format('Y-m-d H:i:s');
    }
}
