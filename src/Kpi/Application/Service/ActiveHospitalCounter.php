<?php

declare(strict_types=1);

namespace App\Kpi\Application\Service;

use App\Import\Application\Cycle\ImportCycleMonitor;
use App\Import\Application\Cycle\ImportCycleStatus;
use App\Kpi\Application\Contract\RecentlyImportingHospitalsReaderInterface;

/**
 * Active hospitals today (#2111), for the admin KPI row and the platform figures of the data import reminder.
 *
 * A participating hospital is active when its upload cycle (chosen rhythm or derived cycle, ADR 051) is on track or
 * delayed, not late (K1–K3). A participating hospital without an assessment (no chosen rhythm and too few imports for a
 * usual cycle, or a chosen rhythm without any import) is active when it had a successful import in the last 30 days.
 */
final readonly class ActiveHospitalCounter
{
    public function __construct(
        private ImportCycleMonitor $cycleMonitor,
        private RecentlyImportingHospitalsReaderInterface $recentlyImportingHospitals,
    ) {
    }

    public function count(): int
    {
        $assessments = $this->cycleMonitor->assessments();

        $active = [];
        foreach ($assessments as $hospitalId => $assessment) {
            if (ImportCycleStatus::Late !== $assessment->status()) {
                $active[$hospitalId] = true;
            }
        }

        foreach ($this->recentlyImportingHospitals->participatingHospitalIdsWithSuccessfulImportLast30Days() as $hospitalId) {
            if (!isset($assessments[$hospitalId])) {
                $active[$hospitalId] = true;
            }
        }

        return \count($active);
    }
}
