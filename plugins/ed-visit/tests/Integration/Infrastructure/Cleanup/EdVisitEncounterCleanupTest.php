<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Tests\Integration\Infrastructure\Cleanup;

use App\Encounter\Application\Contract\EncounterCleanupInterface;
use App\Import\Domain\Enum\ImportType;
use App\Tests\Support\Encounter\EncounterDataFixtures;
use Cois\Plugin\EdVisit\Tests\Support\MatchingDataFixtures;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * The core EncounterCleanup removes an encounter whose ED visit is gone together with its ED matching history (#1300).
 * Moved from the core EncounterCleanupTest (#2714).
 */
#[ResetDatabase]
final class EdVisitEncounterCleanupTest extends KernelTestCase
{
    use EncounterDataFixtures;
    use Factories;
    use MatchingDataFixtures;

    public function testTheMatchingHistoryOfARemovedEncounterGoesWithIt(): void
    {
        self::bootKernel();
        $hospital = $this->encounterHospital();
        $this->allocationAt($hospital, $this->encounterImport($hospital, 'IVENA', ImportType::ALLOCATION), '10:00');
        $encounter = $this->visitAt($hospital, $this->encounterImport($hospital, 'ED'), '10:05');
        $this->matchDay($hospital);
        $connection = $this->encounterEntityManager()->getConnection();
        $connection->executeStatement('DELETE FROM ed_visit WHERE encounter_id = ?', [$encounter]);
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM encounter_match WHERE encounter_id = ?', [$encounter]));

        $cleanup = self::getContainer()->get(EncounterCleanupInterface::class);
        self::assertInstanceOf(EncounterCleanupInterface::class, $cleanup);
        $cleanup->run();

        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM encounter WHERE id = ?', [$encounter]));
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM encounter_match'));
    }
}
