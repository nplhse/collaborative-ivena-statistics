<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Integration\Repository;

use App\Allocation\Application\Hospital\ShortName\ShortNameSightingRecorderInterface;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * Short names found by one import (#3264): new names stay unassigned, and an import is counted once.
 */
#[ResetDatabase]
final class ShortNameSightingRecorderTest extends KernelTestCase
{
    private ShortNameSightingRecorderInterface $recorder;

    private int $hospitalId;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->recorder = self::getContainer()->get(ShortNameSightingRecorderInterface::class);
        $this->hospitalId = (int) HospitalFactory::createOne(['name' => 'Klinikum Nord'])->getId();
    }

    public function testNewNamesStayUnassignedAndFurtherImportsAddToTheCounts(): void
    {
        $this->recorder->record($this->hospitalId, ['Klinikum Nord' => 10], true);
        // Another spelling of the same name, and a name that consists of digits.
        $this->recorder->record($this->hospitalId, [' klinikum  nord' => 5, '4711' => 1], true);

        self::assertSame(['4711 (unassigned): 1/1', 'Klinikum Nord (unassigned): 2/15'], $this->stored());
    }

    public function testARepeatedRunAddsOnlyMissingNames(): void
    {
        $this->recorder->record($this->hospitalId, ['Praxis Ost' => 10], true);

        $this->recorder->record($this->hospitalId, ['Praxis Ost' => 10, 'Praxis West' => 3], false);

        self::assertSame(['Praxis Ost (unassigned): 1/10', 'Praxis West (unassigned): 1/3'], $this->stored());
    }

    public function testAKnownNameIsRecordedForTheHospitalWhoseImportHasItForTheFirstTime(): void
    {
        $otherHospitalId = (int) HospitalFactory::createOne(['name' => 'Klinikum Ost'])->getId();
        $this->recorder->record($this->hospitalId, ['Praxis Ost' => 10], true);

        $this->recorder->record($otherHospitalId, ['Praxis Ost' => 4], false);

        self::assertSame(['Praxis Ost (unassigned): 1/10', 'Praxis Ost (unassigned): 1/4'], $this->stored());
    }

    /**
     * @return list<string> name (assignment): imports/rows
     */
    private function stored(): array
    {
        /** @var list<string> $stored */
        $stored = self::getContainer()->get(Connection::class)->fetchFirstColumn(
            <<<'SQL'
SELECT n.name || CASE WHEN n.hospital_id IS NULL THEN ' (unassigned): ' ELSE ' (assigned): ' END || s.import_count || '/' || s.row_count
FROM hospital_short_name n
JOIN hospital_short_name_sighting s ON s.short_name_id = n.id
ORDER BY n.name, s.row_count DESC
SQL,
        );

        return $stored;
    }
}
