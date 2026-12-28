<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Tests\Integration\Infrastructure\Repository;

use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use Cois\Plugin\EdVisit\Domain\Enum\MtsCatalogKind;
use Cois\Plugin\EdVisit\Infrastructure\Repository\MtsCatalogRepository;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * The insert of provisional first-seen entries (ADR 032, #1157). The other lookups are covered through
 * `MtsCatalogCuration` in the glossary tests.
 */
#[CoversClass(MtsCatalogRepository::class)]
final class MtsCatalogRepositoryTest extends DatabaseKernelTestCase
{
    public function testInsertProvisionalCreatesTheEntryOnceAndIgnoresTheConflict(): void
    {
        $repository = self::getContainer()->get(MtsCatalogRepository::class);
        $firstSeen = new \DateTimeImmutable('2026-10-03 07:00:00');
        $created = new \DateTimeImmutable('2026-11-14 09:30:00');

        $id = $repository->insertProvisional(MtsCatalogKind::Indicator, 'kp_neu', $firstSeen, $created);

        self::assertNotNull($id);
        self::assertSame(
            ['id' => (int) $id, 'german_name' => 'kp_neu', 'source' => 'first_seen', 'status' => 'provisional', 'first_seen_at' => '2026-10-03 07:00:00', 'created_at' => '2026-11-14 09:30:00'],
            self::getContainer()->get(Connection::class)->fetchAssociative("SELECT id, german_name, source, status, first_seen_at, created_at FROM encounter_mts_indicator WHERE code = 'kp_neu'"),
        );
        self::assertNull($repository->insertProvisional(MtsCatalogKind::Indicator, 'kp_neu', $firstSeen, $created));
    }
}
