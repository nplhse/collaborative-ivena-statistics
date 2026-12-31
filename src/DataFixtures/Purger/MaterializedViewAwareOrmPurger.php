<?php

declare(strict_types=1);

namespace App\DataFixtures\Purger;

use App\Install\Infrastructure\Query\ExistingInstallationQuery;
use App\Statistics\Infrastructure\MaterializedView\StatisticsMaterializedViewDropper;
use App\Statistics\Infrastructure\Query\Overview\OverviewMaterializedViewsInstaller;
use Doctrine\Common\DataFixtures\Purger\ORMPurgerInterface;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

final readonly class MaterializedViewAwareOrmPurger implements ORMPurgerInterface
{
    public function __construct(
        private ORMPurgerInterface $inner,
        private StatisticsMaterializedViewDropper $materializedViewDropper,
        private OverviewMaterializedViewsInstaller $materializedViewsInstaller,
        /** @var iterable<FixturePurgeParticipantInterface> */
        private iterable $participants,
        private ExistingInstallationQuery $installation,
        private Connection $connection,
    ) {
    }

    #[\Override]
    public function setEntityManager(EntityManagerInterface $em): void
    {
        $this->inner->setEntityManager($em);
    }

    #[\Override]
    public function purge(): void
    {
        if ($this->installation->hasProtectedImports()) {
            throw new \RuntimeException('The database holds imports that are not synthetic. Fixtures never replace them, nothing was changed.');
        }

        $this->materializedViewDropper->dropAllForSchemaReset();
        $this->materializedViewsInstaller->resetInstallationState();
        // Refers to departments and specialities by plain id columns (#2867), so the ORM purger does not know that it goes first.
        $this->connection->executeStatement('DELETE FROM closure_analysis_interval');
        $this->inner->purge();
        foreach ($this->participants as $participant) {
            $participant->afterPurge();
        }

        $this->materializedViewsInstaller->ensureInstalled();
    }
}
