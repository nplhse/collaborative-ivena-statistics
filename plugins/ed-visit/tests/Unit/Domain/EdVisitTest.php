<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Tests\Unit\Domain;

use App\Allocation\Domain\Entity\Hospital;
use App\Encounter\Domain\Enum\Gender;
use App\Import\Domain\Entity\Import;
use Cois\Plugin\EdVisit\Domain\Entity\EdVisit;
use Cois\Plugin\EdVisit\Domain\Entity\EncounterDisposition;
use Cois\Plugin\EdVisit\Domain\Entity\EncounterTimes;
use Cois\Plugin\EdVisit\Domain\Entity\InitialVitals;
use Cois\Plugin\EdVisit\Domain\Entity\Triage;
use Cois\Plugin\EdVisit\Domain\Enum\AnchorSource;
use Cois\Plugin\EdVisit\Domain\Enum\ArrivalMode;
use Cois\Plugin\EdVisit\Domain\Enum\ArrivalRoute;
use Cois\Plugin\EdVisit\Domain\Enum\CareLevel;
use Cois\Plugin\EdVisit\Domain\Enum\Disposition;
use Cois\Plugin\EdVisit\Domain\Enum\VitalsReference;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EdVisitTest extends TestCase
{
    public function testAnchorIsFirstAssessmentContactWhenSet(): void
    {
        $times = new EncounterTimes(
            edAdmissionAt: new \DateTimeImmutable('2026-10-12 10:02'),
            firstAssessmentContactAt: new \DateTimeImmutable('2026-10-12 10:05'),
        );

        self::assertSame(AnchorSource::Assessment, $times->anchorSource());
        self::assertEquals(new \DateTimeImmutable('2026-10-12 10:05'), $times->anchorAt());
    }

    public function testAnchorFallsBackToEdAdmission(): void
    {
        $times = new EncounterTimes(edAdmissionAt: new \DateTimeImmutable('2026-10-12 10:02'));

        self::assertSame(AnchorSource::Admission, $times->anchorSource());
        self::assertEquals(new \DateTimeImmutable('2026-10-12 10:02'), $times->anchorAt());
    }

    /**
     * @return iterable<string, array{?ArrivalMode, ArrivalRoute}>
     */
    public static function arrivalRoutes(): iterable
    {
        yield 'ambulance (RTW)' => [ArrivalMode::Ambulance, ArrivalRoute::Ems];
        yield 'patient transport (KTW)' => [ArrivalMode::PatientTransport, ArrivalRoute::Ems];
        yield 'physician vehicle (NAW/NEF/ITW)' => [ArrivalMode::PhysicianVehicle, ArrivalRoute::Ems];
        yield 'self-presenter' => [ArrivalMode::Self, ArrivalRoute::Self];
        yield 'other' => [ArrivalMode::Other, ArrivalRoute::Unknown];
        yield 'empty' => [null, ArrivalRoute::Unknown];
    }

    #[DataProvider('arrivalRoutes')]
    public function testArrivalRouteIsDerivedFromArrivalMode(?ArrivalMode $mode, ArrivalRoute $route): void
    {
        self::assertSame($route, ArrivalRoute::fromArrivalMode($mode));
        self::assertSame($route, $this->encounter(arrivalMode: $mode)->getArrivalRoute());
    }

    public function testVisitWithoutTimeAnchorIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('time anchor');

        $this->encounter(times: new EncounterTimes(treatmentEndAt: new \DateTimeImmutable('2026-10-12 12:00')));
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function invalidAges(): iterable
    {
        yield 'negative' => [-1];
        yield 'above 130' => [131];
    }

    #[DataProvider('invalidAges')]
    public function testAgeOutsideZeroTo130IsRejected(int $age): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('Age must be 0–130');

        $this->encounter(age: $age);
    }

    /**
     * The age as the source documents it (#1981): infants with 0, people older than 99 with their age.
     *
     * @return iterable<string, array{int}>
     */
    public static function edgeAges(): iterable
    {
        yield 'infant' => [0];
        yield 'older than IVENA records' => [104];
        yield 'upper bound' => [130];
    }

    #[DataProvider('edgeAges')]
    public function testAgesFromZeroTo130AreKept(int $age): void
    {
        self::assertSame($age, $this->encounter(age: $age)->getEncounter()->getAge());
    }

    public function testFingerprintMustBeLowercaseHexHmac(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->encounter(fingerprint: strtoupper(hash('sha256', 'x')));
    }

    public function testKeyGenerationStartsAtOne(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->encounter(keyGeneration: 0);
    }

    public function testCareLevelOnlyForAdmissionOrExternalTransfer(): void
    {
        self::assertTrue(new EncounterDisposition(Disposition::TransferredExternal, CareLevel::Unknown)->isExternalTransfer());

        $this->expectException(\InvalidArgumentException::class);
        new EncounterDisposition(Disposition::Home, CareLevel::Ward);
    }

    public function testVitalsNeedReferenceWhenAnyValueIsSet(): void
    {
        self::assertFalse(new InitialVitals()->hasAnyValue());

        $this->expectException(\InvalidArgumentException::class);
        new InitialVitals(heartRate: 80);
    }

    public function testMeasurementTimeOnlyWithAdmissionMeasurement(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new InitialVitals(VitalsReference::DocumentedInitial, new \DateTimeImmutable('2026-10-12 10:07'), heartRate: 80);
    }

    public function testPainScoreRange(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new Triage(painScore: 11);
    }

    private function encounter(
        int $age = 40,
        ?string $fingerprint = null,
        int $keyGeneration = 1,
        ?EncounterTimes $times = null,
        ?ArrivalMode $arrivalMode = null,
    ): EdVisit {
        return new EdVisit(
            hospital: new Hospital(),
            import: new Import(),
            keyGeneration: $keyGeneration,
            visitFingerprint: $fingerprint ?? hash('sha256', 'visit'),
            caseKey: hash('sha256', 'case'),
            age: $age,
            gender: Gender::Female,
            times: $times ?? new EncounterTimes(edAdmissionAt: new \DateTimeImmutable('2026-10-12 10:02')),
            arrivalMode: $arrivalMode,
        );
    }
}
