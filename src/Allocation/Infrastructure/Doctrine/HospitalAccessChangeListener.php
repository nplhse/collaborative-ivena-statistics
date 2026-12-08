<?php

declare(strict_types=1);

namespace App\Allocation\Infrastructure\Doctrine;

use App\Allocation\Application\Service\HospitalPermissionAccess;
use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Entity\HospitalAccessGrant;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;

/**
 * Clears the hospital ids that {@see HospitalPermissionAccess} remembers for the request when a flush inserts,
 * changes or deletes a grant or a hospital (#1194), so a request that changes access sees the new state right away.
 * It clears again after the flush, in case another listener asked for the ids while the flush was running.
 *
 * @psalm-suppress UnusedClass Registered as a Doctrine listener.
 */
#[AsDoctrineListener(event: Events::onFlush, connection: 'default')]
#[AsDoctrineListener(event: Events::postFlush, connection: 'default')]
final class HospitalAccessChangeListener
{
    private bool $accessChanged = false;

    /**
     * @param \Closure(): HospitalPermissionAccess $permissionAccess built only when access changes; the access service
     *                                                               needs the entity manager this listener is part of
     */
    public function __construct(
        #[AutowireServiceClosure(HospitalPermissionAccess::class)]
        private readonly \Closure $permissionAccess,
    ) {
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        $unitOfWork = $args->getObjectManager()->getUnitOfWork();
        foreach ([
            $unitOfWork->getScheduledEntityInsertions(),
            $unitOfWork->getScheduledEntityUpdates(),
            $unitOfWork->getScheduledEntityDeletions(),
        ] as $entities) {
            foreach ($entities as $entity) {
                if ($entity instanceof HospitalAccessGrant || $entity instanceof Hospital) {
                    $this->accessChanged = true;
                    ($this->permissionAccess)()->reset();

                    return;
                }
            }
        }
    }

    public function postFlush(): void
    {
        if (!$this->accessChanged) {
            return;
        }

        $this->accessChanged = false;
        ($this->permissionAccess)()->reset();
    }
}
