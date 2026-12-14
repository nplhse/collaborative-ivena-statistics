<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Domain\Entity;

use App\Import\Domain\Entity\ImportBatchRun;
use App\Import\Domain\Enum\ImportBatchRunStatus;
use PHPUnit\Framework\TestCase;

final class ImportBatchRunTest extends TestCase
{
    public function testClosingTheDispatchFinishesTheDispatchPhaseOnly(): void
    {
        $batch = new ImportBatchRun();
        $at = new \DateTimeImmutable('2026-10-22 20:00:00');

        $batch->closeDispatch($at);

        self::assertSame(ImportBatchRunStatus::Finished, $batch->getStatus());
        self::assertSame($at, $batch->getFinishedAt());
        self::assertSame($at, $batch->getDispatchClosedAt());
        self::assertNull($batch->getProcessingFinishedAt(), 'processing ends when the last item is done');
    }
}
