<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Application\DTO;

use App\Import\Application\DTO\ImportRequeueBatchOptions;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class ImportRequeueBatchOptionsTest extends TestCase
{
    #[TestWith([0])]
    #[TestWith([-1])]
    public function testMaxRetriesPerImportBelowOneIsRejected(int $maxRetriesPerImport): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains(sprintf('maxRetriesPerImport must be at least 1, %d given.', $maxRetriesPerImport));

        new ImportRequeueBatchOptions(maxRetriesPerImport: $maxRetriesPerImport);
    }

    public function testOneRetryIsAccepted(): void
    {
        self::assertSame(1, new ImportRequeueBatchOptions(maxRetriesPerImport: 1)->maxRetriesPerImport);
    }
}
