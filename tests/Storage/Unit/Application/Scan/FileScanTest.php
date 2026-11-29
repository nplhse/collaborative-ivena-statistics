<?php

declare(strict_types=1);

namespace App\Tests\Storage\Unit\Application\Scan;

use App\Storage\Application\Scan\FileScan;
use App\Storage\Domain\Enum\MeasurementItemStatus;
use App\Storage\Domain\Enum\StorageCategory;
use App\Storage\Domain\Enum\StorageLocation;
use App\Storage\Domain\ValueObject\StorageMeasurementItem;
use PHPUnit\Framework\TestCase;

final class FileScanTest extends TestCase
{
    public function testTotalCountsMeasuredItemsOnly(): void
    {
        $scan = new FileScan($this->items(), 2, [], true);

        $total = $scan->totalBytes();

        self::assertSame(300, $total);
    }

    public function testTotalIsUnknownForAnIncompleteScan(): void
    {
        $scan = new FileScan($this->items(), 2, [], false);

        $total = $scan->totalBytes();

        self::assertNull($total);
    }

    /**
     * @return list<StorageMeasurementItem>
     */
    private function items(): array
    {
        return [
            new StorageMeasurementItem(StorageLocation::Project, StorageCategory::Application, 'vendor', 300),
            new StorageMeasurementItem(StorageLocation::Project, StorageCategory::Temporary, 'var_cache', null, MeasurementItemStatus::Unavailable),
        ];
    }
}
