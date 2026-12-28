<?php

declare(strict_types=1);

namespace App\Tests\Kpi\Integration\Application\Service;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Enum\SubmissionRhythm;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Kpi\Application\Service\ActiveHospitalCounter;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use Doctrine\DBAL\Connection;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * #2111: today is 29.11.2026 (Berlin); the last 30 days are 31.10.–29.11.2026. A participating hospital is active
 * when its upload cycle is on track or delayed (K1–K3); without a cycle assessment when it had a successful import in
 * the last 30 days.
 */
final class ActiveHospitalCounterTest extends DatabaseKernelTestCase
{
    use ClockSensitiveTrait;

    protected function setUp(): void
    {
        self::mockTime('2026-11-29 12:00:00');
        self::bootKernel();
    }

    public function testCountsOnTrackAndDelayedHospitalsAndTheFallbackForHospitalsWithoutAnAssessment(): void
    {
        // Derived cycle of 31 days (gaps 31, 30, 31, 92); last import 1 November, 28 days ago: on track → active.
        $onTrack = $this->hospital();
        $this->imports($onTrack, ['2026-05-01', '2026-06-01', '2026-07-01', '2026-08-01', '2026-11-01']);
        // Monthly uploads until 1 October: 59 days ago, delayed after 1.5 cycles, late after 3 → delayed → active.
        $delayed = $this->hospital();
        $this->imports($delayed, ['2026-06-01', '2026-07-01', '2026-08-01', '2026-09-01', '2026-10-01']);
        // Monthly uploads until 1 August: 120 days ago, late → not active, although a 30-day row would count it.
        $late = $this->hospital();
        $this->imports($late, ['2026-05-01', '2026-06-01', '2026-07-01', '2026-08-01']);
        $this->successfulKpiDay($late, '2026-11-20');
        // Chosen quarterly, one import on 1 July: 151 days ago, delayed after 120, late after 182 → delayed → active.
        $quarterly = $this->hospital(rhythm: SubmissionRhythm::Quarterly);
        $this->imports($quarterly, ['2026-07-01']);
        // Chosen yearly, one import on 1 June 2025: 546 days ago, late after 545 → not active.
        $yearlyLate = $this->hospital(rhythm: SubmissionRhythm::Yearly);
        $this->imports($yearlyLate, ['2025-06-01']);
        // Too little history (one import), successful on 20 November, 9 days ago → active by the fallback (K1).
        $newRecent = $this->hospital();
        $this->imports($newRecent, ['2026-11-20']);
        $this->successfulKpiDay($newRecent, '2026-11-20');
        // Too little history, last successful import on 30 October, 31 days ago → not active.
        $newOld = $this->hospital();
        $this->imports($newOld, ['2026-10-30']);
        $this->successfulKpiDay($newOld, '2026-10-30');
        // Chosen monthly but never imported → not active.
        $this->hospital(rhythm: SubmissionRhythm::Monthly);
        // Not participating, uploads every month and recently → not active.
        $notParticipating = $this->hospital(participating: false);
        $this->imports($notParticipating, ['2026-08-01', '2026-09-01', '2026-10-01', '2026-11-01']);
        $this->successfulKpiDay($notParticipating, '2026-11-01');

        self::assertSame(4, self::getContainer()->get(ActiveHospitalCounter::class)->count(), 'on track, delayed, quarterly delayed, new with a recent import');
    }

    public function testAPastPeriodIgnoresImportsUploadedAfterIt(): void
    {
        // September 2026 (#2656): imports after the period neither shorten the time since the last import at its start
        // nor count as a delivery.
        $monthly = $this->hospital(rhythm: SubmissionRhythm::Monthly);
        $this->imports($monthly, ['2026-05-15', '2026-10-10']);
        $derived = $this->hospital();
        $this->imports($derived, ['2026-02-01', '2026-03-01', '2026-04-01', '2026-05-01', '2026-10-01', '2026-11-01']);
        $delivered = $this->hospital();
        $this->imports($delivered, ['2026-09-15']);

        $berlin = new \DateTimeZone('Europe/Berlin');
        $count = self::getContainer()->get(ActiveHospitalCounter::class)->countInPeriod(
            new \DateTimeImmutable('2026-09-01', $berlin),
            new \DateTimeImmutable('2026-10-01', $berlin),
        );

        self::assertSame(1, $count, 'only the delivery on 15 September; the other two were late on 1 September');
    }

    public function testNoParticipatingHospitalMeansNoActiveHospital(): void
    {
        self::assertSame(0, self::getContainer()->get(ActiveHospitalCounter::class)->count());
    }

    private function hospital(bool $participating = true, ?SubmissionRhythm $rhythm = null): Hospital
    {
        $state = StateFactory::createOne();

        return HospitalFactory::createOne([
            'state' => $state,
            'dispatchArea' => DispatchAreaFactory::createOne(['state' => $state]),
            'isParticipating' => $participating,
            'submissionRhythm' => $rhythm,
        ]);
    }

    /**
     * @param list<string> $days
     */
    private function imports(Hospital $hospital, array $days): void
    {
        foreach ($days as $day) {
            ImportFactory::createOne([
                'hospital' => $hospital,
                'createdAt' => new \DateTimeImmutable($day.' 09:00'),
                'status' => ImportStatus::COMPLETED,
                'type' => ImportType::ALLOCATION,
            ]);
        }
    }

    /**
     * The nightly aggregation is not run here; the fallback reads the per-hospital row of the day.
     */
    private function successfulKpiDay(Hospital $hospital, string $date): void
    {
        self::getContainer()->get(Connection::class)->insert('kpi_daily', [
            'date' => $date,
            'hospital_id' => $hospital->getId(),
            'imports_count' => 1,
            'successful_imports_count' => 1,
            'records_total' => 10,
            'records_processed' => 10,
            'records_rejected' => 0,
            'failed_imports_count' => 0,
            'created_at' => '2026-11-29 10:00:00',
        ]);
    }
}
