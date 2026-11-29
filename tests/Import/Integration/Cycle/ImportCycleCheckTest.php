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

    public function testOnlyCompletedAllocationImportsOfParticipatingHospitalsCount(): void
    {
        self::mockTime('2026-11-29 12:00:00');
        self::bootKernel();

        // Monthly until 1 August: 120 days ago on 29 November, cycle 31, overdue after 93 days.
        $overdue = $this->hospital(true);
        $this->imports($overdue, ['2026-05-01', '2026-06-01', '2026-07-01', '2026-08-01']);
        // Same history plus a partial import on 1 November: gaps 31, 30, 31, 92 → cycle 31; 28 days ago, on track.
        $onTime = $this->hospital(true);
        $this->imports($onTime, ['2026-05-01', '2026-06-01', '2026-07-01', '2026-08-01']);
        $this->imports($onTime, ['2026-11-01'], ImportStatus::PARTIAL);
        // Later imports that failed or hold closures do not count.
        $this->imports($overdue, ['2026-11-01'], ImportStatus::FAILED);
        $this->imports($overdue, ['2026-11-02'], ImportStatus::COMPLETED, ImportType::CLOSURE);
        // Not participating: never judged.
        $inactive = $this->hospital(false);
        $this->imports($inactive, ['2026-05-01', '2026-06-01', '2026-07-01', '2026-08-01']);
        // Stopped more than twelve months ago: too little history in the window.
        $stopped = $this->hospital(true);
        $this->imports($stopped, ['2025-08-01', '2025-09-01', '2025-10-01', '2025-11-01']);

        $warnings = [];
        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('warning')->willReturnCallback(static function (string $message, array $context) use (&$warnings): void {
            $warnings[] = [$message, $context];
        });
        $jobRun = new CurrentJobRun();
        $jobRun->begin();
        $monitor = self::getContainer()->get(ImportCycleMonitor::class);
        new CheckImportCyclesMessageHandler($monitor, $jobRun, $logger)(new CheckImportCyclesMessage());

        self::assertSame([
            ['import.cycle_overdue', ['hospital_id' => $overdue->getId(), 'days_since_last_import' => 120, 'expected_cycle_days' => 31]],
        ], $warnings);
        self::assertSame(['hospitals_checked' => 2, 'hospitals_overdue' => 1], $jobRun->metrics());
        self::assertSame(ImportCycleStatus::OnTrack, $monitor->assessment((int) $onTime->getId())?->status());
        self::assertArrayNotHasKey((int) $inactive->getId(), $monitor->assessments());
        self::assertArrayNotHasKey((int) $stopped->getId(), $monitor->assessments());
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
