<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Query;

use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Import\Domain\Entity\Import;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Statistics\Application\DTO\ImportAllocationRange;
use App\Statistics\Infrastructure\Query\ImportAllocationRangeQuery;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The range for the closure volume request: the export range of the import, and for each missing end the
 * first allocation or one second after the last allocation of the import in the projection.
 */
final class ImportAllocationRangeQueryTest extends DatabaseKernelTestCase
{
    private int $nextProjectionId = 1;

    /**
     * @return iterable<string, array{?string, ?string, ?string, ?string}>
     */
    public static function exportRanges(): iterable
    {
        yield 'export range stored' => ['2026-03-01 00:00:00', '2026-04-01 00:00:00', '2026-03-01 00:00:00', '2026-04-01 00:00:00'];
        yield 'no export range' => [null, null, '2026-03-05 08:00:00', '2026-03-20 17:30:01'];
        yield 'export start only' => ['2026-03-01 00:00:00', null, '2026-03-01 00:00:00', '2026-03-20 17:30:01'];
        yield 'export end only' => [null, '2026-04-01 00:00:00', '2026-03-05 08:00:00', '2026-04-01 00:00:00'];
    }

    #[DataProvider('exportRanges')]
    public function testEachEndComesFromTheExportRangeOrElseFromTheProjectedAllocations(
        ?string $exportStartsAt,
        ?string $exportEndsAt,
        ?string $expectedFrom,
        ?string $expectedToExclusive,
    ): void {
        self::bootKernel();
        $import = $this->import($exportStartsAt, $exportEndsAt);
        // Allocations on 5, 12 and 20 March; another import's allocation on 25 March does not count.
        $this->allocations($import, ['2026-03-12 12:00:00', '2026-03-05 08:00:00', '2026-03-20 17:30:00']);
        $this->allocations($this->import(null, null), ['2026-03-25 09:00:00']);

        $range = self::getContainer()->get(ImportAllocationRangeQuery::class)->forImport((int) $import->getId());

        self::assertEquals(
            new ImportAllocationRange(
                (int) $import->getHospital()?->getId(),
                null === $expectedFrom ? null : new \DateTimeImmutable($expectedFrom),
                null === $expectedToExclusive ? null : new \DateTimeImmutable($expectedToExclusive),
            ),
            $range,
        );
    }

    public function testAnImportWithoutExportRangeOrAllocationsHasAnOpenRange(): void
    {
        self::bootKernel();
        $import = $this->import(null, null);

        $range = self::getContainer()->get(ImportAllocationRangeQuery::class)->forImport((int) $import->getId());

        self::assertEquals(new ImportAllocationRange((int) $import->getHospital()?->getId(), null, null), $range);
    }

    public function testAnUnknownImportHasNoRange(): void
    {
        self::bootKernel();

        $range = self::getContainer()->get(ImportAllocationRangeQuery::class)->forImport(999_999);

        self::assertNull($range);
    }

    private function import(?string $exportStartsAt, ?string $exportEndsAt): Import
    {
        return ImportFactory::createOne([
            'hospital' => HospitalFactory::createOne(),
            'exportStartsAt' => null === $exportStartsAt ? null : new \DateTimeImmutable($exportStartsAt),
            'exportEndsAt' => null === $exportEndsAt ? null : new \DateTimeImmutable($exportEndsAt),
        ]);
    }

    /**
     * @param list<string> $createdAt
     */
    private function allocations(Import $import, array $createdAt): void
    {
        $connection = self::getContainer()->get(Connection::class);
        foreach ($createdAt as $value) {
            $at = new \DateTimeImmutable($value);
            $connection->insert('allocation_stats_projection', [
                'id' => $this->nextProjectionId++,
                'import_id' => (int) $import->getId(),
                'hospital_id' => (int) $import->getHospital()?->getId(),
                'state_id' => 1,
                'dispatch_area_id' => 1,
                'speciality_id' => 1,
                'department_id' => 1,
                'assignment_id' => 1,
                'created_at' => $at->format('Y-m-d H:i:s'),
                'arrival_at' => $at->format('Y-m-d H:i:s'),
                'created_year' => (int) $at->format('Y'),
                'created_quarter' => intdiv((int) $at->format('n') - 1, 3) + 1,
                'created_month' => (int) $at->format('n'),
                'created_week' => (int) $at->format('W'),
                'created_day' => (int) $at->format('j'),
                'created_weekday' => (int) $at->format('N'),
                'created_hour' => (int) $at->format('G'),
                'day_time_bucket_code' => 1,
                'shift_bucket_code' => 1,
                'transport_time_minutes' => 30,
                'urgency_code' => 1,
            ]);
        }
    }
}
