<?php

declare(strict_types=1);

namespace App\Tests\Import\Integration\Cycle;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Application\Cycle\ImportCycleMonitor;
use App\Import\Application\Cycle\ImportCycleStatus;
use App\Import\Application\Message\CheckImportCyclesMessage;
use App\Import\Application\MessageHandler\CheckImportCyclesMessageHandler;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Shared\Infrastructure\Monitoring\JobRun\CurrentJobRun;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Factory\UserFactory;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * #770: the daily check reads completed allocation imports of participating hospitals only.
 */
final class ImportCycleCheckTest extends DatabaseKernelTestCase
{
    use ClockSensitiveTrait;

    protected function setUp(): void
    {
        self::mockTime('2026-11-29 12:00:00');
        self::bootKernel();
    }

    public function testOverdueHospitalIsLoggedWithItsCycle(): void
    {
        $hospitals = $this->hospitalsOfAllKinds();
        $warnings = [];
        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('warning')->willReturnCallback(static function (string $message, array $context) use (&$warnings): void {
            $warnings[] = [$message, $context];
        });
        $jobRun = new CurrentJobRun();
        $jobRun->begin();

        new CheckImportCyclesMessageHandler(self::getContainer()->get(ImportCycleMonitor::class), $jobRun, $logger)(new CheckImportCyclesMessage());

        self::assertSame([
            ['import.cycle_overdue', ['hospital_id' => $hospitals['overdue']->getId(), 'days_since_last_import' => 120, 'expected_cycle_days' => 31]],
        ], $warnings);
    }

    public function testCheckCountsOnlyParticipatingHospitalsWithEnoughHistory(): void
    {
        $this->hospitalsOfAllKinds();
        $jobRun = new CurrentJobRun();
        $jobRun->begin();

        new CheckImportCyclesMessageHandler(self::getContainer()->get(ImportCycleMonitor::class), $jobRun, $this->createStub(LoggerInterface::class))(new CheckImportCyclesMessage());

        self::assertSame(['hospitals_checked' => 2, 'hospitals_overdue' => 1], $jobRun->metrics());
    }

    public function testRecentPartialImportKeepsTheHospitalOnTrack(): void
    {
        // Gaps 31, 30, 31, 92 → cycle 31; the partial import on 1 November is 28 days ago.
        $onTime = $this->hospital(true);
        $this->imports($onTime, ['2026-05-01', '2026-06-01', '2026-07-01', '2026-08-01']);
        $this->imports($onTime, ['2026-11-01'], ImportStatus::PARTIAL);

        $assessment = self::getContainer()->get(ImportCycleMonitor::class)->assessment((int) $onTime->getId());

        self::assertSame(ImportCycleStatus::OnTrack, $assessment?->status());
    }

    public function testNonParticipatingHospitalIsNeverJudged(): void
    {
        $inactive = $this->hospital(false);
        $this->imports($inactive, ['2026-05-01', '2026-06-01', '2026-07-01', '2026-08-01']);

        $assessments = self::getContainer()->get(ImportCycleMonitor::class)->assessments();

        self::assertArrayNotHasKey((int) $inactive->getId(), $assessments);
    }

    public function testHospitalThatStoppedMoreThanTwelveMonthsAgoIsNotJudged(): void
    {
        // Too little history in the window.
        $stopped = $this->hospital(true);
        $this->imports($stopped, ['2025-08-01', '2025-09-01', '2025-10-01', '2025-11-01']);

        $assessments = self::getContainer()->get(ImportCycleMonitor::class)->assessments();

        self::assertArrayNotHasKey((int) $stopped->getId(), $assessments);
    }

    public function testAssessmentsAreLoadedOncePerMonitor(): void
    {
        $monitor = self::getContainer()->get(ImportCycleMonitor::class);
        $monitor->assessments();
        // Judged on a fresh load, but this monitor has already loaded its assessments.
        $later = $this->hospital(true);
        $this->imports($later, ['2026-05-01', '2026-06-01', '2026-07-01', '2026-08-01']);

        $assessments = $monitor->assessments();

        self::assertArrayNotHasKey((int) $later->getId(), $assessments);
    }

    /**
     * Four hospitals on 29 November 2026; only "overdue" and "onTime" are judged.
     *
     * @return array{overdue: Hospital, onTime: Hospital, inactive: Hospital, stopped: Hospital}
     */
    private function hospitalsOfAllKinds(): array
    {
        // Monthly until 1 August: 120 days ago, cycle 31, overdue after 93 days.
        $overdue = $this->hospital(true);
        $this->imports($overdue, ['2026-05-01', '2026-06-01', '2026-07-01', '2026-08-01']);
        // Later imports that failed or hold closures do not count.
        $this->imports($overdue, ['2026-11-01'], ImportStatus::FAILED);
        $this->imports($overdue, ['2026-11-02'], ImportStatus::COMPLETED, ImportType::CLOSURE);
        // Same history plus a partial import on 1 November: on track.
        $onTime = $this->hospital(true);
        $this->imports($onTime, ['2026-05-01', '2026-06-01', '2026-07-01', '2026-08-01']);
        $this->imports($onTime, ['2026-11-01'], ImportStatus::PARTIAL);
        // Not participating: never judged.
        $inactive = $this->hospital(false);
        $this->imports($inactive, ['2026-05-01', '2026-06-01', '2026-07-01', '2026-08-01']);
        // Stopped more than twelve months ago: too little history in the window.
        $stopped = $this->hospital(true);
        $this->imports($stopped, ['2025-08-01', '2025-09-01', '2025-10-01', '2025-11-01']);

        return ['overdue' => $overdue, 'onTime' => $onTime, 'inactive' => $inactive, 'stopped' => $stopped];
    }

    private function hospital(bool $participating): Hospital
    {
        $state = StateFactory::createOne();

        return HospitalFactory::createOne([
            'owner' => UserFactory::createOne(['email' => \sprintf('cycle-%s@example.test', bin2hex(random_bytes(4)))]),
            'state' => $state,
            'dispatchArea' => DispatchAreaFactory::createOne(['state' => $state]),
            'isParticipating' => $participating,
        ]);
    }

    /**
     * @param list<string> $days
     */
    private function imports(Hospital $hospital, array $days, ImportStatus $status = ImportStatus::COMPLETED, ImportType $type = ImportType::ALLOCATION): void
    {
        foreach ($days as $day) {
            ImportFactory::createOne([
                'hospital' => $hospital,
                'createdAt' => new \DateTimeImmutable($day.' 09:00'),
                'status' => $status,
                'type' => $type,
            ]);
        }
    }
}
