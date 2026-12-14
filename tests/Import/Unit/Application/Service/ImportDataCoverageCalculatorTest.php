<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Application\Service;

use App\Import\Application\Contracts\ImportCoverageReaderInterface;
use App\Import\Application\Service\ImportDataCoverageCalculator;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportType;
use App\Import\Domain\ValueObject\ImportDataCoverage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(ImportDataCoverageCalculator::class)]
final class ImportDataCoverageCalculatorTest extends TestCase
{
    #[Test]
    public function readsAllocationCoverageForAllocationImports(): void
    {
        $import = $this->import(ImportType::ALLOCATION);

        new ImportDataCoverageCalculator($this->reader())->apply($import);

        self::assertEquals($this->coverage('2026-09-01'), $import->getDataCoverage());
    }

    #[Test]
    public function readsClosureCoverageForClosureImports(): void
    {
        $result = new ImportDataCoverageCalculator($this->reader())->calculate($this->import(ImportType::CLOSURE));

        self::assertEquals($this->coverage('2026-09-04'), $result);
    }

    #[Test]
    public function skipsUnsavedImports(): void
    {
        $result = new ImportDataCoverageCalculator($this->reader())->calculate(new Import()->setType(ImportType::ALLOCATION));

        self::assertNull($result);
    }

    /**
     * Allocation and closure coverage differ by day, so the result shows which one was read.
     * Both answer only for import id 7; any other id returns null and fails the return type.
     */
    private function reader(): ImportCoverageReaderInterface
    {
        $reader = $this->createStub(ImportCoverageReaderInterface::class);
        $reader->method('allocationCoverage')->willReturnMap([[7, $this->coverage('2026-09-01')]]);
        $reader->method('closureCoverage')->willReturnMap([[7, $this->coverage('2026-09-04')]]);

        return $reader;
    }

    private function import(ImportType $type): Import
    {
        $import = new Import()->setType($type);
        new \ReflectionProperty(Import::class, 'id')->setValue($import, 7);

        return $import;
    }

    private function coverage(string $day): ImportDataCoverage
    {
        return new ImportDataCoverage(1, new \DateTimeImmutable($day.' 10:00:00'), new \DateTimeImmutable($day.' 11:00:00'), [$day => 1]);
    }
}
