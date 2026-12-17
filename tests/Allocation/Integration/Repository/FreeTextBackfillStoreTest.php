<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Integration\Repository;

use App\Allocation\Application\FreeText\Extraction\FreeTextExtractionBackfill;
use App\Allocation\Application\FreeText\Extraction\FreeTextFactExtractor;
use App\Tests\Support\Allocation\FreeTextAllocationFixture;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * The backfill with its real store and registry on a small, invented fixture (ADR 054).
 */
#[ResetDatabase]
final class FreeTextBackfillStoreTest extends KernelTestCase
{
    use Factories;
    use FreeTextAllocationFixture;

    /**
     * Fixture in id order: 'MTK 3-83-1, VRE' (never extracted), NULL, 'WM 3-84-2, 3-82-1, Isolation wegen Fantasiekeim'
     * (extracted with version 0, with a stale link), '   ', 'liegend, 3MRGN, kein COVID' (never extracted), 'MTK 3-83-1'
     * (already current, no link on purpose).
     * Batch size 2.
     * Expected: 3 allocations extracted (1st, 3rd, 5th); links: 1st → MTK|3-83-1 at 0; 3rd → WM|3-84-2 at 0 and
     * area|3-82-1 at 1, the stale link removed; 3 vehicle rows created; versions [1, NULL, 1, NULL, 1, 1]; the current
     * 6th allocation is untouched (still no link). Pathogens [vre], NULL, [], NULL, [mrgn3], NULL (COVID is negated);
     * unknown-pathogen flags false, NULL, true (Fantasiekeim), NULL, false, NULL. A second run extracts nothing.
     */
    public function testExtractsPendingAllocationsOnly(): void
    {
        self::bootKernel();
        $this->createFreeTextBase();
        $this->allocationWithNotes('MTK 3-83-1, VRE');
        $this->allocationWithNotes(null);
        $this->allocationWithNotes('WM 3-84-2, 3-82-1, Isolation wegen Fantasiekeim', ['freeTextExtractorVersion' => 0]);
        $this->allocationWithNotes('   ');
        $this->allocationWithNotes('liegend, 3MRGN, kein COVID');
        $this->allocationWithNotes('MTK 3-83-1', ['freeTextExtractorVersion' => FreeTextFactExtractor::VERSION]);
        $ids = array_map(intval(...), $this->connection()->fetchFirstColumn('SELECT id FROM allocation ORDER BY id'));
        $this->staleLink($ids[2]);

        $result = $this->backfill()->run(2);

        self::assertSame(3, $result['summary']->filledTexts);
        self::assertSame(3, $result['created_vehicles']);
        self::assertSame(
            [
                ['allocation_id' => $ids[0], 'position' => 0, 'region_code' => 'MTK', 'call_sign' => '3-83-1'],
                ['allocation_id' => $ids[2], 'position' => 0, 'region_code' => 'WM', 'call_sign' => '3-84-2'],
                ['allocation_id' => $ids[2], 'position' => 1, 'region_code' => null, 'call_sign' => '3-82-1'],
            ],
            $this->connection()->fetchAllAssociative(
                'SELECT av.allocation_id, av.position, v.region_code, v.call_sign FROM allocation_vehicle av JOIN vehicle v ON v.id = av.vehicle_id ORDER BY av.allocation_id, av.position',
            ),
        );
        $version = FreeTextFactExtractor::VERSION;
        self::assertSame(
            [$version, null, $version, null, $version, $version],
            array_map(static fn (mixed $v): ?int => null === $v ? null : (int) $v, $this->connection()->fetchFirstColumn('SELECT free_text_extractor_version FROM allocation ORDER BY id')),
        );
        self::assertSame(
            ['["vre"]', null, '[]', null, '["mrgn3"]', null],
            $this->connection()->fetchFirstColumn('SELECT free_text_pathogens::text FROM allocation ORDER BY id'),
        );
        self::assertSame(
            [false, null, true, null, false, null],
            $this->connection()->fetchFirstColumn('SELECT free_text_unknown_pathogen FROM allocation ORDER BY id'),
        );

        self::assertSame(0, $this->backfill()->run(2)['summary']->filledTexts);
    }

    /** A link of an earlier extraction that the backfill must replace. */
    private function staleLink(int $allocationId): void
    {
        $this->connection()->executeStatement("INSERT INTO vehicle (region_code, call_sign, type, type_basis, status, created_at) VALUES ('OLD', '9-99-9', 'unknown', 'middle_group', 'proposed', now())");
        $this->connection()->executeStatement("INSERT INTO allocation_vehicle (allocation_id, vehicle_id, position) SELECT :id, id, 0 FROM vehicle WHERE region_code = 'OLD'", ['id' => $allocationId]);
    }

    private function backfill(): FreeTextExtractionBackfill
    {
        /** @var FreeTextExtractionBackfill $backfill */
        $backfill = self::getContainer()->get(FreeTextExtractionBackfill::class);

        return $backfill;
    }

    private function connection(): Connection
    {
        /** @var Connection $connection */
        $connection = self::getContainer()->get(Connection::class);

        return $connection;
    }
}
