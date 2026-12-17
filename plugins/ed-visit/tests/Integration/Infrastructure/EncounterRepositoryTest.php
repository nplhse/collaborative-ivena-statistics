<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Tests\Integration\Infrastructure;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Encounter\Domain\Enum\AnchorSource;
use App\Encounter\Domain\Enum\CaseStatus;
use App\Encounter\Domain\Enum\EncounterInsertOutcome;
use App\Encounter\Domain\Enum\Sex;
use App\Tests\Support\Encounter\EncounterDataFixtures;
use Cois\Plugin\EdVisit\Domain\Entity\EdVisit;
use Cois\Plugin\EdVisit\Domain\Entity\EncounterDisposition;
use Cois\Plugin\EdVisit\Domain\Entity\EncounterTimes;
use Cois\Plugin\EdVisit\Domain\Entity\InitialVitals;
use Cois\Plugin\EdVisit\Domain\Entity\Retriage;
use Cois\Plugin\EdVisit\Domain\Entity\Triage;
use Cois\Plugin\EdVisit\Domain\Enum\AdmissionType;
use Cois\Plugin\EdVisit\Domain\Enum\ArrivalMode;
use Cois\Plugin\EdVisit\Domain\Enum\ArrivalRoute;
use Cois\Plugin\EdVisit\Domain\Enum\CareLevel;
use Cois\Plugin\EdVisit\Domain\Enum\Disposition;
use Cois\Plugin\EdVisit\Domain\Enum\IsolationCode;
use Cois\Plugin\EdVisit\Domain\Enum\MtsCategory;
use Cois\Plugin\EdVisit\Domain\Enum\ReferralSource;
use Cois\Plugin\EdVisit\Domain\Enum\VitalsReference;
use Cois\Plugin\EdVisit\Tests\Support\EdVisitDataFixtures;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * EncounterRepository::insertIfNew(): stored fields, the anchor and duplicate detection by fingerprint (ADR 029).
 * Visits of EncounterDataFixtures: one visit per day, identified by its date.
 *
 * Reprocessing an import with overlapping visits is tested in
 * tests/Encounter/Integration/Infrastructure/Import/EncounterImportRunTest::testReprocessKeepsTheImportsUnchangedVisitsAndTouchesNoOtherImport.
 */
#[ResetDatabase]
final class EncounterRepositoryTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use EdVisitDataFixtures;
    use EncounterDataFixtures;
    use Factories;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
    }

    public function testInsertStoresEveryFieldOfTheVisit(): void
    {
        self::mockTime('2026-11-12 09:30:00');
        $hospital = $this->encounterHospital();
        $import = $this->encounterImport($hospital, 'A');
        $department = DepartmentFactory::createOne(['name' => 'Internal medicine']);
        $at = static fn (string $time): \DateTimeImmutable => new \DateTimeImmutable('2026-10-12 '.$time);

        $outcome = $this->encounterRepository()->insertIfNew(new EdVisit(
            hospital: $hospital,
            import: $import,
            keyGeneration: 2,
            visitFingerprint: self::fingerprintFor('2026-10-12'),
            caseKey: hash('sha256', 'case|full'),
            age: 81,
            sex: Sex::Diverse,
            times: new EncounterTimes(
                edAdmissionAt: $at('10:02'),
                firstAssessmentContactAt: $at('10:05'),
                assessmentStartAt: $at('10:06'),
                assessmentEndAt: $at('10:09'),
                physicianTargetAt: $at('10:15'),
                firstPhysicianAt: $at('10:14'),
                treatmentEndAt: $at('13:40'),
                edDischargeAt: $at('13:55'),
                adminAdmissionAt: $at('10:20'),
                adminDischargeAt: new \DateTimeImmutable('2026-10-19 11:00'),
                preInpatientAdmissionAt: null,
            ),
            arrivalMode: ArrivalMode::PhysicianVehicle,
            referralSource: ReferralSource::EmergencyPhysician,
            admissionType: AdmissionType::Emergency,
            caseStatus: CaseStatus::Inpatient,
            triage: new Triage(MtsCategory::Orange, 'chest_pain', 'cardiac_pain', 7),
            retriage: new Retriage(MtsCategory::Yellow, 'chest_pain', 'pleuritic_pain', $at('11:30')),
            disposition: new EncounterDisposition(Disposition::Admitted, CareLevel::Icu),
            admittingDepartment: $department,
            vitals: new InitialVitals(VitalsReference::AdmissionMeasurement, $at('10:07'), 165, 95, 112, '38.4', 24, 130, 91, 14),
            workAccident: true,
            tetanusProtected: true,
            isolation: [IsolationCode::Mrsa, IsolationCode::Covid19, IsolationCode::Mrsa],
        ));

        self::assertSame(EncounterInsertOutcome::Inserted, $outcome);

        $em = $this->encounterEntityManager();
        $em->clear();
        $visit = $em->getRepository(EdVisit::class)->findOneBy(['visitFingerprint' => self::fingerprintFor('2026-10-12')]);
        self::assertInstanceOf(EdVisit::class, $visit);

        self::assertNotNull($visit->getId());
        self::assertSame(self::fingerprintFor('2026-10-12'), $visit->getVisitFingerprint());
        self::assertEquals(new \DateTimeImmutable('2026-11-12 09:30:00'), $visit->getCreatedAt());
        self::assertSame($hospital->getId(), $visit->getHospital()->getId());
        self::assertSame($import->getId(), $visit->getImport()->getId());
        self::assertSame(2, $visit->getKeyGeneration());
        self::assertSame(hash('sha256', 'case|full'), $visit->getCaseKey());
        self::assertSame(AnchorSource::Assessment, $visit->getAnchorSource());
        self::assertEquals($at('10:05'), $visit->getAnchorAt());
        self::assertSame(81, $visit->getAge());
        self::assertSame(Sex::Diverse, $visit->getSex());
        self::assertSame(ArrivalMode::PhysicianVehicle, $visit->getArrivalMode());
        self::assertSame(ArrivalRoute::Ems, $visit->getArrivalRoute());
        self::assertSame(ReferralSource::EmergencyPhysician, $visit->getReferralSource());
        self::assertSame(AdmissionType::Emergency, $visit->getAdmissionType());
        self::assertSame(CaseStatus::Inpatient, $visit->getCaseStatus());

        $times = $visit->getTimes();
        self::assertEquals($at('10:02'), $times->getEdAdmissionAt());
        self::assertEquals($at('10:05'), $times->getFirstAssessmentContactAt());
        self::assertEquals($at('10:06'), $times->getAssessmentStartAt());
        self::assertEquals($at('10:09'), $times->getAssessmentEndAt());
        self::assertEquals($at('10:15'), $times->getPhysicianTargetAt());
        self::assertEquals($at('10:14'), $times->getFirstPhysicianAt());
        self::assertEquals($at('13:40'), $times->getTreatmentEndAt());
        self::assertEquals($at('10:20'), $times->getAdminAdmissionAt());
        self::assertEquals($at('13:55'), $times->getEdDischargeAt());
        self::assertEquals(new \DateTimeImmutable('2026-10-19 11:00'), $times->getAdminDischargeAt());
        self::assertNull($times->getPreInpatientAdmissionAt());

        self::assertSame(MtsCategory::Orange, $visit->getTriage()->getCategory());
        self::assertSame('chest_pain', $visit->getTriage()->getDiagram());
        self::assertSame('cardiac_pain', $visit->getTriage()->getIndicator());
        self::assertSame(7, $visit->getTriage()->getPainScore());
        self::assertSame(MtsCategory::Yellow, $visit->getRetriage()->getCategory());
        self::assertSame('chest_pain', $visit->getRetriage()->getDiagram());
        self::assertSame('pleuritic_pain', $visit->getRetriage()->getIndicator());
        self::assertEquals($at('11:30'), $visit->getRetriage()->getAt());

        self::assertTrue($visit->getDisposition()->isAdmission());
        self::assertSame(CareLevel::Icu, $visit->getDisposition()->getCareLevel());
        self::assertSame($department->getId(), $visit->getAdmittingDepartment()?->getId());

        $vitals = $visit->getVitals();
        self::assertSame(VitalsReference::AdmissionMeasurement, $vitals->getReference());
        self::assertEquals($at('10:07'), $vitals->getMeasuredAt());
        self::assertSame([165, 95, 112, '38.4', 24, 130, 91, 14], [
            $vitals->getBpSystolic(), $vitals->getBpDiastolic(), $vitals->getHeartRate(), $vitals->getTemperature(),
            $vitals->getRespiratoryRate(), $vitals->getGlucose(), $vitals->getSpo2(), $vitals->getGcs(),
        ]);

        self::assertTrue($visit->getWorkAccident());
        self::assertTrue($visit->getTetanusProtected());
        self::assertSame([IsolationCode::Covid19, IsolationCode::Mrsa], $visit->getIsolation());
    }

    public function testVisitWithoutAssessmentContactIsAnchoredOnAdmission(): void
    {
        $hospital = $this->encounterHospital();
        $import = $this->encounterImport($hospital, 'A');

        $this->encounterRepository()->insertIfNew(new EdVisit(
            hospital: $hospital,
            import: $import,
            keyGeneration: 1,
            visitFingerprint: self::fingerprintFor('2026-10-13'),
            caseKey: hash('sha256', 'case|minimal'),
            age: 1,
            sex: Sex::Male,
            times: new EncounterTimes(edAdmissionAt: new \DateTimeImmutable('2026-10-13 00:01')),
        ));

        $em = $this->encounterEntityManager();
        $em->clear();
        $visit = $em->getRepository(EdVisit::class)->findOneBy(['visitFingerprint' => self::fingerprintFor('2026-10-13')]);
        self::assertInstanceOf(EdVisit::class, $visit);
        self::assertSame(AnchorSource::Admission, $visit->getAnchorSource());
        self::assertEquals(new \DateTimeImmutable('2026-10-13 00:01'), $visit->getAnchorAt());
        self::assertNull($visit->getVitals()->getReference());
        self::assertNull($visit->getDisposition()->getCode());
        self::assertNull($visit->getWorkAccident(), 'not documented');
        self::assertNull($visit->getTetanusProtected(), 'not documented');
        self::assertSame(ArrivalRoute::Unknown, $visit->getArrivalRoute());
        self::assertSame([], $visit->getIsolation());
    }

    /**
     * Import A has visits on 1, 5, 10, 12 and 15 October, import B on 10, 12, 15, 20 and 31 October.
     */
    public function testAnOverlappingImportSkipsTheKnownVisits(): void
    {
        $hospital = $this->encounterHospital();
        $importA = $this->encounterImport($hospital, 'A');
        $importB = $this->encounterImport($hospital, 'B');
        $this->importVisits($hospital, $importA, ['2026-10-01', '2026-10-05', '2026-10-10', '2026-10-12', '2026-10-15']);

        $outcomesB = $this->importVisits($hospital, $importB, ['2026-10-10', '2026-10-12', '2026-10-15', '2026-10-20', '2026-10-31']);

        self::assertSame([
            '2026-10-10' => EncounterInsertOutcome::Duplicate,
            '2026-10-12' => EncounterInsertOutcome::Duplicate,
            '2026-10-15' => EncounterInsertOutcome::Duplicate,
            '2026-10-20' => EncounterInsertOutcome::Inserted,
            '2026-10-31' => EncounterInsertOutcome::Inserted,
        ], $outcomesB);
        self::assertSame([
            'A' => ['2026-10-01', '2026-10-05', '2026-10-10', '2026-10-12', '2026-10-15'],
            'B' => ['2026-10-20', '2026-10-31'],
        ], $this->visitDaysByImport($hospital));
    }

    public function testAKnownVisitIsNotChangedByALaterImport(): void
    {
        $hospital = $this->encounterHospital();
        $importA = $this->encounterImport($hospital, 'A');
        $importB = $this->encounterImport($hospital, 'B');
        $this->importVisits($hospital, $importA, ['2026-10-12']);
        $before = $this->findVisit('2026-10-12');
        // Same visit in B with a different age (a correction in a later export): not applied.
        $corrected = new EdVisit(
            hospital: $hospital,
            import: $importB,
            keyGeneration: 1,
            visitFingerprint: self::fingerprintFor('2026-10-12'),
            caseKey: hash('sha256', 'case|2026-10-12'),
            age: 55,
            sex: $before->getSex(),
            times: $before->getTimes(),
        );

        $outcome = $this->encounterRepository()->insertIfNew($corrected);

        self::assertSame(EncounterInsertOutcome::Duplicate, $outcome);
        $after = $this->findVisit('2026-10-12');
        self::assertSame(54, $after->getAge());
        self::assertSame($importA->getId(), $after->getImport()->getId());
        self::assertTrue($before->getVisitUid()->equals($after->getVisitUid()));
    }

    /**
     * @return iterable<string, array{bool, int, EncounterInsertOutcome}>
     */
    public static function sameFingerprint(): iterable
    {
        yield 'same hospital and key generation' => [false, 1, EncounterInsertOutcome::Duplicate];
        yield 'another key generation' => [false, 2, EncounterInsertOutcome::Inserted];
        yield 'another hospital' => [true, 1, EncounterInsertOutcome::Inserted];
    }

    /**
     * A visit on 12 October of generation 1 is known; the same fingerprint arrives again.
     */
    #[DataProvider('sameFingerprint')]
    public function testTheSameFingerprintIsOnlyADuplicateInTheSameHospitalAndKeyGeneration(bool $otherHospital, int $keyGeneration, EncounterInsertOutcome $expected): void
    {
        $hospital = $this->encounterHospital();
        $this->encounterRepository()->insertIfNew($this->visitOn($hospital, $this->encounterImport($hospital, 'A'), '2026-10-12'));
        $arriving = $this->arrivingHospital($hospital, $otherHospital);
        $visit = $this->visitOn($arriving, $this->encounterImport($arriving, 'B'), '2026-10-12', $keyGeneration);

        $outcome = $this->encounterRepository()->insertIfNew($visit);

        self::assertSame($expected, $outcome);
    }

    private function arrivingHospital(Hospital $known, bool $other): Hospital
    {
        return $other ? $this->encounterHospital() : $known;
    }

    private function findVisit(string $day): EdVisit
    {
        $em = $this->encounterEntityManager();
        $em->clear();
        $visit = $em->getRepository(EdVisit::class)->findOneBy(['visitFingerprint' => self::fingerprintFor($day)]);
        self::assertInstanceOf(EdVisit::class, $visit);

        return $visit;
    }
}
