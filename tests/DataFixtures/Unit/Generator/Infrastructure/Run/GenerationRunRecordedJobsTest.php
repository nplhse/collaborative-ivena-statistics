<?php

declare(strict_types=1);

namespace App\Tests\DataFixtures\Unit\Generator\Infrastructure\Run;

use App\DataFixtures\Generator\Application\Run\Message\FinishGenerationRun;
use App\DataFixtures\Generator\Application\Run\Message\ProjectGeneratedHospital;
use App\DataFixtures\Generator\Infrastructure\Run\GenerationRunRecordedJobs;
use PHPUnit\Framework\TestCase;

final class GenerationRunRecordedJobsTest extends TestCase
{
    public function testTheBackgroundStagesAreRecordedAsJobs(): void
    {
        self::assertSame(
            [ProjectGeneratedHospital::class => 'generation_project_hospital', FinishGenerationRun::class => 'generation_finish_run'],
            new GenerationRunRecordedJobs()->recordedJobs(),
        );
    }
}
