<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Domain\Entity;

use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportExportPeriodSource;
use App\Import\Domain\ValueObject\ImportDataCoverage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Import::class)]
final class ImportTest extends TestCase
{
    public function testDataCoverageIsNotCalculatedUntilApplied(): void
    {
        $import = new Import();

        $coverage = $import->getDataCoverage();

        self::assertNull($coverage);
    }

    public function testApplyingNewDataCoverageStoresItAndReportsAChange(): void
    {
        $import = new Import();
        $coverage = $this->twoDayCoverage();

        $changed = $import->applyDataCoverage($coverage);

        self::assertTrue($changed);
        self::assertEquals($coverage, $import->getDataCoverage());
    }

    public function testApplyingTheSameDataCoverageAgainReportsNoChange(): void
    {
        $import = new Import();
        $import->applyDataCoverage($this->twoDayCoverage());

        $changed = $import->applyDataCoverage($this->twoDayCoverage());

        self::assertFalse($changed);
        self::assertEquals($this->twoDayCoverage(), $import->getDataCoverage());
    }

    public function testApplyingEmptyDataCoverageReplacesTheStoredCoverage(): void
    {
        $import = new Import();
        $import->applyDataCoverage($this->twoDayCoverage());

        $changed = $import->applyDataCoverage(ImportDataCoverage::empty());

        self::assertTrue($changed);
        self::assertTrue($import->getDataCoverage()?->isEmpty());
    }

    public function testApplyingNoDataCoverageClearsTheStoredCoverage(): void
    {
        $import = new Import();
        $import->applyDataCoverage(ImportDataCoverage::empty());

        $changed = $import->applyDataCoverage(null);

        self::assertTrue($changed);
        self::assertNull($import->getDataCoverage());
    }

    public function testApplyingADerivedExportPeriodStoresItAsDerived(): void
    {
        $import = new Import();

        $changed = $import->applyDerivedExportPeriod(new \DateTimeImmutable('2026-03-01'), new \DateTimeImmutable('2026-04-01'));

        self::assertTrue($changed);
        self::assertSame(ImportExportPeriodSource::DERIVED, $import->getExportPeriodSource());
        self::assertSame('2026-03-01', $import->getExportStartsAt()?->format('Y-m-d'));
        self::assertSame('2026-04-01', $import->getExportEndsAt()?->format('Y-m-d'));
    }

    public function testApplyingTheSameDerivedExportPeriodAgainReportsNoChange(): void
    {
        $import = new Import();
        $import->applyDerivedExportPeriod(new \DateTimeImmutable('2026-03-01'), new \DateTimeImmutable('2026-04-01'));

        $changed = $import->applyDerivedExportPeriod(new \DateTimeImmutable('2026-03-01'), new \DateTimeImmutable('2026-04-01'));

        self::assertFalse($changed);
    }

    public function testADerivedExportPeriodDoesNotReplaceAManualOne(): void
    {
        $import = new Import();
        $import->setExportStartsAt(new \DateTimeImmutable('2026-02-01'))
            ->setExportEndsAt(new \DateTimeImmutable('2026-03-01'))
            ->setExportPeriodSource(ImportExportPeriodSource::MANUAL);

        $changed = $import->applyDerivedExportPeriod(new \DateTimeImmutable('2026-03-01'), new \DateTimeImmutable('2026-04-01'));

        self::assertFalse($changed);
        self::assertSame('2026-02-01', $import->getExportStartsAt()?->format('Y-m-d'));
        self::assertSame(ImportExportPeriodSource::MANUAL, $import->getExportPeriodSource());
    }

    public function testAnImportWithoutRowsGetsAnEmptyDerivedExportPeriod(): void
    {
        $import = new Import();

        $changed = $import->applyDerivedExportPeriod(null, null);

        self::assertTrue($changed);
        self::assertSame(ImportExportPeriodSource::DERIVED, $import->getExportPeriodSource());
        self::assertNull($import->getExportStartsAt());
        self::assertNull($import->getExportEndsAt());
    }

    private function twoDayCoverage(): ImportDataCoverage
    {
        return new ImportDataCoverage(
            2,
            new \DateTimeImmutable('2026-09-01 08:00:00'),
            new \DateTimeImmutable('2026-09-03 09:00:00'),
            ['2026-09-01' => 1, '2026-09-03' => 1],
        );
    }
}
