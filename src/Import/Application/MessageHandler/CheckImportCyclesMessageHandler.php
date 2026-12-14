<?php

declare(strict_types=1);

namespace App\Import\Application\MessageHandler;

use App\Import\Application\Cycle\ImportCycleMonitor;
use App\Import\Application\Message\CheckImportCyclesMessage;
use App\Shared\Application\JobRun\CurrentJobRunInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Daily scheduler job `import_cycle_check` (#770, ADR 019 job run log). Each overdue hospital is one warning
 * `import.cycle_overdue` with numbers only, which a Sentry log alert picks up.
 *
 * @psalm-suppress UnusedClass Registered via #[AsMessageHandler].
 */
#[AsMessageHandler]
final readonly class CheckImportCyclesMessageHandler
{
    public function __construct(
        private ImportCycleMonitor $monitor,
        private CurrentJobRunInterface $jobRun,
        #[Target('import')]
        private LoggerInterface $importLogger,
    ) {
    }

    /** @psalm-suppress UnusedParam The message type selects the handler; it carries no data. */
    public function __invoke(CheckImportCyclesMessage $message): void
    {
        $assessments = $this->monitor->assessments();
        $overdue = 0;
        foreach ($assessments as $assessment) {
            if (!$assessment->isOverdue()) {
                continue;
            }

            ++$overdue;
            $this->importLogger->warning('import.cycle_overdue', [
                'hospital_id' => $assessment->hospitalId,
                'days_since_last_import' => $assessment->daysSinceLastImport,
                'expected_cycle_days' => $assessment->expectedCycleDays,
            ]);
        }

        $this->jobRun->addMetrics(['hospitals_checked' => \count($assessments), 'hospitals_overdue' => $overdue]);
    }
}
