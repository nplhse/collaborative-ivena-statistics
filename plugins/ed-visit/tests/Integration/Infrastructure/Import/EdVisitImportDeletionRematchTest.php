<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Tests\Integration\Infrastructure\Import;

use App\Allocation\Domain\Entity\Hospital;
use App\Import\Application\Service\ImportDeletionService;
use App\Import\Domain\Enum\ImportType;
use App\Tests\Support\Encounter\EncounterDataFixtures;
use Cois\Plugin\EdVisit\Tests\Support\MatchingDataFixtures;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Deleting an ED import frees the allocations its encounters held (#1644): a corrected file of the same day is then
 * matched completely, as in a clean run. Moved from the core EncounterImportDeletionCleanupTest (#2714).
 *
 * Allocations X (10:00) and Y (11:00); ED import A with visits at 10:05 and 11:05, both linked by the matcher.
 */
#[ResetDatabase]
final class EdVisitImportDeletionRematchTest extends KernelTestCase
{
    use EncounterDataFixtures;
    use Factories;
    use MatchingDataFixtures;

    public function testACorrectedFileOfTheSameDayIsThenLinkedCompletely(): void
    {
        self::bootKernel();
        $hospital = $this->encounterHospital();
        $ivena = $this->encounterImport($hospital, 'IVENA', ImportType::ALLOCATION);
        $allocationX = (int) $this->allocationAt($hospital, $ivena, '10:00')->getId();
        $allocationY = (int) $this->allocationAt($hospital, $ivena, '11:00')->getId();
        $edA = $this->encounterImport($hospital, 'ED A');
        $this->visitAt($hospital, $edA, '10:05');
        $this->visitAt($hospital, $edA, '11:05');
        $this->matchDay($hospital);
        $deletion = self::getContainer()->get(ImportDeletionService::class);
        self::assertInstanceOf(ImportDeletionService::class, $deletion);

        $deletion->delete($edA);
        $edB = $this->encounterImport($hospital, 'ED B');
        $this->visitAt($hospital, $edB, '10:05');
        $this->visitAt($hospital, $edB, '11:05');
        $this->matchDay($hospital);

        self::assertSame([$allocationX, $allocationY], $this->linkedAllocations($hospital));
    }

    /**
     * @return list<int>
     */
    private function linkedAllocations(Hospital $hospital): array
    {
        return array_map(intval(...), $this->encounterEntityManager()->getConnection()->fetchFirstColumn(
            'SELECT allocation_id FROM encounter WHERE hospital_id = ? AND allocation_id IS NOT NULL ORDER BY allocation_id',
            [$hospital->getId()],
        ));
    }
}
