<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Integration\Fixtures\Plugin\InpatientStay;

use App\Allocation\Domain\Entity\Hospital;
use App\Import\Domain\Entity\Import;
use App\Tests\Support\Encounter\EncounterDataFixtures;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * The fact source of the test plugin returns one row per encounter (ADR 059, "Uniqueness"): encounter "A" has two
 * stays and counts the earlier one, "B" stays 5 days, "C" has a discharge before its admission, one stay has no
 * encounter.
 */
#[ResetDatabase]
final class InpatientStayFactSourceTest extends KernelTestCase
{
    use EncounterDataFixtures;

    private Hospital $hospital;

    private Import $stayImport;

    public function testEachEncounterHasOneRowFromItsEarliestStay(): void
    {
        self::bootKernel();
        $this->hospital = $this->encounterHospital();
        $visits = $this->encounterImport($this->hospital, 'visits');
        $this->stayImport = $this->encounterImport($this->hospital, 'inpatient stays');
        $a = $this->insertTestVisit($this->hospital, $visits, 'A', 'A');
        $b = $this->insertTestVisit($this->hospital, $visits, 'B', 'B');
        $c = $this->insertTestVisit($this->hospital, $visits, 'C', 'C');

        $this->stay('a-later', $a, '2026-10-20 08:00', '2026-10-30 08:00');
        $this->stay('a-earlier', $a, '2026-10-12 10:00', '2026-10-14 10:00');
        $this->stay('b', $b, '2026-10-12 10:00', '2026-10-17 10:00');
        $this->stay('c', $c, '2026-10-12 10:00', '2026-10-12 09:00');
        $this->stay('unassigned', null, '2026-10-12 10:00', '2026-10-13 10:00');

        self::assertSame([
            ['encounter_id' => $a, 'length_of_stay_minutes' => 2880, 'length_of_stay_class' => 'under_3_days'],
            ['encounter_id' => $b, 'length_of_stay_minutes' => 7200, 'length_of_stay_class' => '3_to_7_days'],
            ['encounter_id' => $c, 'length_of_stay_minutes' => -60, 'length_of_stay_class' => null],
        ], $this->connection()->fetchAllAssociative('SELECT encounter_id, length_of_stay_minutes, length_of_stay_class FROM test_inpatient_stay_facts ORDER BY encounter_id'));
    }

    private function stay(string $stay, ?int $encounterId, string $admittedAt, string $dischargedAt): void
    {
        $this->connection()->executeStatement(
            'INSERT INTO test_inpatient_stay (hospital_id, key_generation, import_id, encounter_id, stay_fingerprint, case_key, admitted_at, discharge_diagnosis, discharged_at)
             VALUES (?, 1, ?, ?, ?, ?, ?, NULL, ?)',
            [$this->hospital->getId(), $this->stayImport->getId(), $encounterId, hash('sha256', 'stay|'.$stay), hash('sha256', 'case|'.$stay), $admittedAt, $dischargedAt],
        );
    }

    private function connection(): Connection
    {
        return $this->encounterEntityManager()->getConnection();
    }
}
