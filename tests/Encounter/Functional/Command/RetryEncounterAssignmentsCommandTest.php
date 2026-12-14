<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Functional\Command;

use App\Allocation\Domain\Entity\Hospital;
use App\Encounter\Contract\Assignment\AssignmentRequest;
use App\Encounter\Contract\Assignment\EncounterAssignmentsInterface;
use App\Encounter\Contract\Import\SchemaWriteContext;
use App\Encounter\Domain\Enum\Sex;
use App\Import\Domain\Entity\Import;
use App\Tests\Fixtures\Plugin\InpatientStay\InpatientStayDimension;
use App\Tests\Support\Encounter\EncounterDataFixtures;
use App\Tests\Support\Encounter\EncounterFileBuilder;
use Cois\Plugin\EdVisit\Domain\Entity\EdVisit;
use Cois\Plugin\EdVisit\Domain\Entity\EncounterTimes;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * The operator command of the regular assignment retry (#1307), with one stay of the test bundle that was kept
 * without candidate and whose visit D arrived later. The retry rules are covered by AssignmentRetrierTest.
 */
#[ResetDatabase]
final class RetryEncounterAssignmentsCommandTest extends KernelTestCase
{
    use EncounterDataFixtures;
    use Factories;

    private Hospital $hospital;

    private int $stayId;

    private int $visitId;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->hospital = $this->encounterHospital();
        $stayImport = $this->encounterImport($this->hospital, 'inpatient stays');
        $this->stayId = $this->pendingStay($stayImport, 'D');
        $this->visitId = $this->visit($this->encounterImport($this->hospital, 'ed visits'), 'D');
    }

    public function testWithoutOptionEveryHospitalWithWaitingRecordsIsRetried(): void
    {
        $tester = $this->tester();

        $exitCode = $tester->execute(['--apply' => true]);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertStringContainsString('Retried the waiting encounter assignments.', $tester->getDisplay());
        self::assertSame($this->visitId, $this->stayEncounter());
    }

    public function testTheHospitalOptionRetriesThatHospital(): void
    {
        $tester = $this->tester();

        $exitCode = $tester->execute(['--hospital' => (string) $this->hospital->getId(), '--apply' => true]);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertSame($this->visitId, $this->stayEncounter());
    }

    public function testWithoutApplyOnlyTheHospitalsAreNamed(): void
    {
        $tester = $this->tester();

        $exitCode = $tester->execute([]);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertStringContainsString(sprintf('would retry the waiting encounter assignments of 1 hospital(s) (%d)', $this->hospital->getId()), (string) preg_replace('/\s+(?:!\s+)?/', ' ', $tester->getDisplay()));
        self::assertNull($this->stayEncounter());
    }

    public function testANegativeHospitalIsRefused(): void
    {
        $tester = $this->tester();

        $exitCode = $tester->execute(['--hospital' => '-1']);

        self::assertSame(Command::INVALID, $exitCode);
        self::assertStringContainsString('Pass --hospital=<id> or leave it out.', $tester->getDisplay());
        self::assertNull($this->stayEncounter());
    }

    private function tester(): CommandTester
    {
        return new CommandTester(new Application(self::$kernel)->find('app:encounter:retry-assignments'));
    }

    /**
     * A stay of the test bundle without encounter and its pending record, as the bundle's handler writes them.
     */
    private function pendingStay(Import $import, string $case): int
    {
        $hospitalId = (int) $this->hospital->getId();
        $stayId = (int) $this->connection()->fetchOne(
            'INSERT INTO test_inpatient_stay (hospital_id, key_generation, import_id, encounter_id, stay_fingerprint, case_key, admitted_at, discharge_diagnosis, discharged_at)
             VALUES (?, 1, ?, NULL, ?, ?, ?, ?, NULL) RETURNING id',
            [$hospitalId, $import->getId(), hash('sha256', 'stay|'.$case), EncounterFileBuilder::caseKey($case), '2026-10-12 17:20:00', 'J18.9'],
        );
        $request = new AssignmentRequest($hospitalId, 1, null, EncounterFileBuilder::caseKey($case), new \DateTimeImmutable('2026-10-12 17:20'));
        $assignments = self::getContainer()->get(EncounterAssignmentsInterface::class);
        self::assertInstanceOf(EncounterAssignmentsInterface::class, $assignments);
        $assignments->recordPending(new SchemaWriteContext($hospitalId, (int) $import->getId(), 1), InpatientStayDimension::SCHEMA, (string) $stayId, $request, $assignments->find($request));
        $this->encounterEntityManager()->flush();

        return $stayId;
    }

    private function visit(Import $import, string $case): int
    {
        $id = $this->encounterRepository()->insertIfNewReturningId(new EdVisit(
            hospital: $this->hospital,
            import: $import,
            keyGeneration: 1,
            visitFingerprint: hash('sha256', 'visit|'.$case),
            caseKey: EncounterFileBuilder::caseKey($case),
            age: 54,
            sex: Sex::Female,
            times: new EncounterTimes(firstAssessmentContactAt: new \DateTimeImmutable('2026-10-12 08:15')),
        ));
        self::assertIsInt($id);

        return $id;
    }

    private function stayEncounter(): ?int
    {
        $id = $this->connection()->fetchOne('SELECT encounter_id FROM test_inpatient_stay WHERE id = ?', [$this->stayId]);

        return null === $id ? null : (int) $id;
    }

    private function connection(): Connection
    {
        return $this->encounterEntityManager()->getConnection();
    }
}
