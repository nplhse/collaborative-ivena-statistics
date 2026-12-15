<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Application\Service;

use App\Import\Application\Service\ImportRequeueResumeResolver;
use App\Import\Domain\Entity\ImportBatchRun;
use App\Import\Domain\Entity\ImportBatchRunItem;
use App\Import\Domain\Enum\ImportBatchRunItemStatus;
use PHPUnit\Framework\TestCase;

final class ImportRequeueResumeResolverTest extends TestCase
{
    private ImportRequeueResumeResolver $resolver;

    /** @var list<array{id: int, name: ?string, filePath: ?string, hospitalId: ?int}> */
    private array $imports;

    protected function setUp(): void
    {
        $this->resolver = new ImportRequeueResumeResolver();
        $this->imports = [
            ['id' => 5, 'name' => 'A', 'filePath' => 'a.csv', 'hospitalId' => 1],
            ['id' => 10, 'name' => 'B', 'filePath' => 'b.csv', 'hospitalId' => 1],
            ['id' => 20, 'name' => 'C', 'filePath' => 'c.csv', 'hospitalId' => 1],
        ];
    }

    public function testReturnsAllImportsWhenNoRun(): void
    {
        $slice = $this->resolver->resolveSlice($this->imports, null, 3);

        self::assertSame($this->imports, $slice);
    }

    public function testResumeAfterRunningRetriesSameImport(): void
    {
        $run = $this->runWithLastItem(10, ImportBatchRunItemStatus::Running, 1);

        $slice = $this->resolver->resolveSlice($this->imports, $run, 3);

        self::assertSame([
            ['id' => 10, 'name' => 'B', 'filePath' => 'b.csv', 'hospitalId' => 1],
            ['id' => 20, 'name' => 'C', 'filePath' => 'c.csv', 'hospitalId' => 1],
        ], $slice);
    }

    public function testResumeAfterQueuedStartsWithNextImport(): void
    {
        $run = $this->runWithLastItem(10, ImportBatchRunItemStatus::Queued, 1);

        $slice = $this->resolver->resolveSlice($this->imports, $run, 3);

        self::assertSame([
            ['id' => 20, 'name' => 'C', 'filePath' => 'c.csv', 'hospitalId' => 1],
        ], $slice);
    }

    public function testResumeAfterDispatchFailedRetriesSameImport(): void
    {
        $run = $this->runWithLastItem(5, ImportBatchRunItemStatus::DispatchFailed, 2);

        $slice = $this->resolver->resolveSlice($this->imports, $run, 3);

        self::assertSame($this->imports, $slice);
    }

    public function testMaxRetriesReturnsEmptySlice(): void
    {
        $run = $this->runWithLastItem(5, ImportBatchRunItemStatus::DispatchFailed, 3);

        $slice = $this->resolver->resolveSlice($this->imports, $run, 3);

        self::assertSame([], $slice);
    }

    public function testResolveStartImportIdIsNullAfterMaxRetries(): void
    {
        $run = $this->runWithLastItem(5, ImportBatchRunItemStatus::DispatchFailed, 3);

        $startImportId = $this->resolver->resolveStartImportId($run->getLastItem(), 3);

        self::assertNull($startImportId);
    }

    public function testResolveStartImportIdForQueuedReturnsLastImportId(): void
    {
        $item = new ImportBatchRunItem(10, 'B');
        $item->setStatus(ImportBatchRunItemStatus::Queued);

        $startImportId = $this->resolver->resolveStartImportId($item, 3);

        self::assertSame(10, $startImportId);
    }

    private function runWithLastItem(int $importId, ImportBatchRunItemStatus $status, int $attemptCount): ImportBatchRun
    {
        $run = new ImportBatchRun([]);
        $item = new ImportBatchRunItem($importId, 'Test');
        $item->setStatus($status);
        for ($i = 0; $i < $attemptCount; ++$i) {
            $item->incrementAttemptCount();
        }
        $run->addItem($item);

        return $run;
    }
}
