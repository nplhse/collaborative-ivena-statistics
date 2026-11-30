<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Domain\Entity;

use App\Import\Domain\Entity\ImportBatchRunItem;
use App\Import\Domain\Enum\ImportBatchRunItemStatus;
use App\Import\Domain\Enum\ImportRunStatus;
use PHPUnit\Framework\TestCase;

final class ImportBatchRunItemTest extends TestCase
{
    public function testItemsMirrorTheOutcomeOfTheirRun(): void
    {
        $item = new ImportBatchRunItem(1);
        $at = new \DateTimeImmutable('2026-10-22 20:00:00');

        $item->markFinishedBy(ImportRunStatus::Partial, $at);

        self::assertSame(ImportBatchRunItemStatus::Partial, $item->getStatus());
        self::assertSame($at, $item->getFinishedAt());
    }
}
