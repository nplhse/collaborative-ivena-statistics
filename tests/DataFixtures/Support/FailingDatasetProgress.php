<?php

declare(strict_types=1);

namespace App\Tests\DataFixtures\Support;

use App\DataFixtures\Generator\Application\Dataset\DatasetHospitalPlan;
use App\DataFixtures\Generator\Application\Dataset\DatasetProgress;
use App\DataFixtures\Generator\Application\GeneratedMonth;

/**
 * Fails every hospital of a run after its first written month, as a crash in the middle of a hospital would.
 */
final class FailingDatasetProgress implements DatasetProgress
{
    public function hospitalStarted(DatasetHospitalPlan $hospital): void
    {
    }

    public function monthGenerated(DatasetHospitalPlan $hospital, string $month, GeneratedMonth $generated): void
    {
        throw new \RuntimeException('Simulated failure after '.$month);
    }

    public function hospitalFinished(DatasetHospitalPlan $hospital): void
    {
    }

    public function hospitalFailed(DatasetHospitalPlan $hospital, string $message): void
    {
    }
}
