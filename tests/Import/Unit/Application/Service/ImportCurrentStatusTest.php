<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Application\Service;

use App\Import\Application\Contracts\ImportRunLookupInterface;
use App\Import\Application\Service\ImportCurrentStatus;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Entity\ImportRun;
use App\Import\Domain\Enum\ImportRunStatus;
use App\Import\Domain\Enum\ImportRunTrigger;
use App\Import\Domain\Enum\ImportStatus;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

final class ImportCurrentStatusTest extends TestCase
{
    #[TestWith([ImportStatus::FAILED, ImportRunStatus::Queued, ImportStatus::PENDING])]
    #[TestWith([ImportStatus::COMPLETED, ImportRunStatus::Queued, ImportStatus::PENDING])]
    #[TestWith([ImportStatus::RUNNING, ImportRunStatus::Running, ImportStatus::RUNNING])]
    #[TestWith([ImportStatus::COMPLETED, ImportRunStatus::Completed, ImportStatus::COMPLETED])]
    public function testAnOpenRunHidesThePreviousResult(ImportStatus $import, ImportRunStatus $run, ImportStatus $expected): void
    {
        $entity = new Import()->setStatus($import);
        $current = new ImportRun(Uuid::v7(), $entity, ImportRunTrigger::Reprocess);
        new \ReflectionProperty(ImportRun::class, 'status')->setValue($current, $run);
        $entity->setCurrentRunId($current->getId());
        $runs = $this->createStub(ImportRunLookupInterface::class);
        $runs->method('findById')->willReturn($current);

        self::assertSame($expected, new ImportCurrentStatus($runs)->of($entity));
    }

    public function testAnImportWithoutARunKeepsItsStatus(): void
    {
        $runs = $this->createStub(ImportRunLookupInterface::class);

        self::assertSame(ImportStatus::FAILED, new ImportCurrentStatus($runs)->of(new Import()->setStatus(ImportStatus::FAILED)));
    }
}
