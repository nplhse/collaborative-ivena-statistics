<?php

declare(strict_types=1);

namespace App\Tests\Import\Integration\Application\MessageHandler;

use App\Allocation\Application\FreeText\Extraction\FreeTextFactExtractor;
use App\Allocation\Domain\Entity\Allocation;
use App\Allocation\Domain\Entity\AllocationVehicle;
use App\Allocation\Domain\Enum\VehicleDispatchAreaBasis;
use App\Allocation\Domain\Enum\VehiclePrefix;
use App\Allocation\Domain\Enum\VehicleStatus;
use App\Allocation\Domain\Enum\VehicleType;
use App\Allocation\Domain\Enum\VehicleTypeBasis;
use Doctrine\DBAL\Connection;

/**
 * ADR 054: the import reads the call signs from the free text and links the vehicles to the allocation; a reprocess
 * links the same vehicle rows again. All free texts are invented.
 */
final class ImportAllocationsMessageHandlerFreeTextTest extends ImportAllocationsMessageHandlerTestCase
{
    /**
     * Rows (one minute apart, so none is a duplicate):
     *   10:19 'MTK 3-83-1, NEF 3-82-1' → MTK|3-83-1 (rtw) at 0, area|3-82-1 (nef) at 1 with prefix nef
     *   10:20 'mtk 3-83-1'             → the same MTK|3-83-1 row at 0
     *   10:21 'liegend'                → no vehicle, but extracted (version set)
     *   10:22 ''                       → nothing, version NULL
     * Expected: 2 vehicle rows, 3 links, versions [1, 1, 1, NULL]; after a reprocess still 2 rows and 3 links.
     */
    public function testLinksVehiclesAndKeepsTheRowsOnReprocess(): void
    {
        ['id' => $id] = $this->arrangeCsvImport($this->csv([
            '10:19' => 'MTK 3-83-1, NEF 3-82-1',
            '10:20' => 'mtk 3-83-1',
            '10:21' => 'liegend',
            '10:22' => '',
        ]));

        $this->processInNewRun($id);

        $expectedVehicles = [
            ['region_code' => null, 'call_sign' => '3-82-1', 'dispatch_area_basis' => 'assumed', 'type' => 'nef', 'status' => 'proposed'],
            ['region_code' => 'MTK', 'call_sign' => '3-83-1', 'dispatch_area_basis' => null, 'type' => 'rtw', 'status' => 'proposed'],
        ];
        $expectedLinks = [
            ['minute' => '10:19', 'position' => 0, 'call_sign' => '3-83-1', 'written_prefix' => null],
            ['minute' => '10:19', 'position' => 1, 'call_sign' => '3-82-1', 'written_prefix' => 'nef'],
            ['minute' => '10:20', 'position' => 0, 'call_sign' => '3-83-1', 'written_prefix' => null],
        ];

        self::assertSame($expectedVehicles, $this->vehicles());
        self::assertSame($expectedLinks, $this->links($id));
        self::assertSame([FreeTextFactExtractor::VERSION, FreeTextFactExtractor::VERSION, FreeTextFactExtractor::VERSION, null], $this->versions($id));
        $vehicleIds = $this->vehicleIds();

        $this->processInNewRun($id);

        self::assertSame($vehicleIds, $this->vehicleIds());
        self::assertSame($expectedLinks, $this->links($id));
    }

    /**
     * The rows written with plain SQL read back through the Doctrine mapping. Row 'MTK 3-83-1, NEF 3-82-1' →
     * position 0: MTK|3-83-1, rtw from the middle group, no dispatch area; position 1: 3-82-1 with prefix nef, nef from
     * the middle group, the allocation's dispatch area assumed. Both proposed, not aliased, never updated. The
     * appended 'VRE pos., Isolation wegen Fantasiekeim' gives the pathogens [vre] and the unknown-pathogen flag; 'aus KH
     * Irgendwo' gives the open term irgendwo, which no catalog hospital matches.
     */
    public function testLinksReadBackThroughTheMapping(): void
    {
        ['id' => $id] = $this->arrangeCsvImport($this->csv(['10:19' => 'MTK 3-83-1, NEF 3-82-1, VRE pos., Isolation wegen Fantasiekeim, aus KH Irgendwo']));
        $this->processInNewRun($id);
        $this->em->clear();

        $allocation = $this->em->getRepository(Allocation::class)->findOneBy(['import' => $id]);
        self::assertInstanceOf(Allocation::class, $allocation);
        self::assertSame(FreeTextFactExtractor::VERSION, $allocation->getFreeTextExtractorVersion());
        self::assertSame(['vre'], $allocation->getFreeTextPathogens());
        self::assertTrue($allocation->isFreeTextUnknownPathogen());

        $terms = $allocation->getReferringTerms()->toArray();
        self::assertCount(1, $terms);
        $term = reset($terms);
        self::assertSame('irgendwo', $term->getReferringTerm()->getTerm());
        self::assertNull($term->getReferringTerm()->getDecision());
        self::assertNull($term->getResolvedHospital());
        self::assertNull($term->getResolvedBy());

        $links = $allocation->getVehicles()->toArray();
        self::assertSame([0, 1], array_map(static fn (AllocationVehicle $link): int => $link->getPosition(), $links));
        [$coded, $assumed] = $links;
        self::assertNotNull($coded->getId());
        self::assertSame($allocation, $coded->getAllocation());
        self::assertNull($coded->getWrittenPrefix());
        self::assertSame(VehiclePrefix::NEF, $assumed->getWrittenPrefix());

        $codedVehicle = $coded->getVehicle();
        self::assertNotNull($codedVehicle->getId());
        self::assertSame(['MTK', '3-83-1', VehicleType::RTW, VehicleTypeBasis::MIDDLE_GROUP, VehicleStatus::PROPOSED], [
            $codedVehicle->getRegionCode(), $codedVehicle->getCallSign(), $codedVehicle->getType(), $codedVehicle->getTypeBasis(), $codedVehicle->getStatus(),
        ]);
        self::assertNull($codedVehicle->getDispatchArea());
        self::assertNull($codedVehicle->getDispatchAreaBasis());

        $assumedVehicle = $assumed->getVehicle();
        self::assertNull($assumedVehicle->getRegionCode());
        self::assertSame(VehicleType::NEF, $assumedVehicle->getType());
        self::assertSame(VehicleDispatchAreaBasis::ASSUMED, $assumedVehicle->getDispatchAreaBasis());
        self::assertSame($allocation->getDispatchArea()?->getId(), $assumedVehicle->getDispatchArea()?->getId());
        self::assertNull($assumedVehicle->getAliasOf());
        self::assertNull($assumedVehicle->getUpdatedAt());
        self::assertInstanceOf(\DateTimeImmutable::class, $assumedVehicle->getCreatedAt());
    }

    /**
     * @param array<string, string> $notesByMinute
     */
    private function csv(array $notesByMinute): string
    {
        $rows = [];
        foreach ($notesByMinute as $minute => $notes) {
            $rows[] = array_values([...self::ROW, 'Uhrzeit' => $minute, 'Uhrzeit (Erstellungsdatum)' => $minute, 'Freitext' => $notes]);
        }

        return $this->encodeCsvRows([...array_keys(self::ROW), 'Freitext'], $rows);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function vehicles(): array
    {
        return $this->connection()->fetchAllAssociative('SELECT region_code, call_sign, dispatch_area_basis, type, status FROM vehicle ORDER BY call_sign');
    }

    /**
     * @return list<int|string>
     */
    private function vehicleIds(): array
    {
        return $this->connection()->fetchFirstColumn('SELECT id FROM vehicle ORDER BY id');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function links(int $importId): array
    {
        return $this->connection()->fetchAllAssociative(
            <<<'SQL'
SELECT to_char(a.created_at, 'HH24:MI') AS minute, av.position, v.call_sign, av.written_prefix
FROM allocation_vehicle av
JOIN allocation a ON a.id = av.allocation_id
JOIN vehicle v ON v.id = av.vehicle_id
WHERE a.import_id = :import
ORDER BY a.created_at, av.position
SQL,
            ['import' => $importId],
        );
    }

    /**
     * @return list<int|null>
     */
    private function versions(int $importId): array
    {
        return array_map(
            static fn (mixed $version): ?int => null === $version ? null : (int) $version,
            $this->connection()->fetchFirstColumn('SELECT free_text_extractor_version FROM allocation WHERE import_id = :import ORDER BY created_at', ['import' => $importId]),
        );
    }

    private function connection(): Connection
    {
        return $this->em->getConnection();
    }
}
