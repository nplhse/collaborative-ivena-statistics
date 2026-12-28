<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Tests\Integration\Infrastructure\Query;

use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use Cois\Plugin\EdVisit\Domain\Enum\MtsCatalogKind;
use Cois\Plugin\EdVisit\Infrastructure\Query\MtsCatalogFirstSeenQuery;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Which codes resolve before a first-seen entry is created (ADR 032, #1157). The stored codes of `ed_visit` are
 * covered through the backfill in `MtsCatalogFirstSeenImportTest`.
 *
 * Fixture on top of the seeded catalog: the diagram `kp_diagramm`, the diagram alias `kp_diagramm_alias` and the
 * indicator alias `kp_indikator_alias`.
 */
#[CoversClass(MtsCatalogFirstSeenQuery::class)]
final class MtsCatalogFirstSeenQueryTest extends DatabaseKernelTestCase
{
    private const array CODES = ['kp_diagramm', 'kp_diagramm_alias', 'kp_indikator_alias', 'kp_unbekannt'];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->connection()->insert('encounter_mts_diagram', [
            'code' => 'kp_diagramm',
            'german_name' => 'KP Diagramm',
            'source' => 'manual',
            'status' => 'curated',
            'created_at' => '2026-11-01 08:00:00',
        ]);
        $this->alias(MtsCatalogKind::Diagram, 'kp_diagramm_alias');
        $this->alias(MtsCatalogKind::Indicator, 'kp_indikator_alias');
    }

    public function testDiagramEntriesAndDiagramAliasesAreKnown(): void
    {
        self::assertEqualsCanonicalizing(
            ['kp_diagramm', 'kp_diagramm_alias'],
            $this->query()->knownCodes(MtsCatalogKind::Diagram, self::CODES),
        );
    }

    public function testIndicatorsSeeOnlyTheirOwnTableAndAliases(): void
    {
        self::assertSame(['kp_indikator_alias'], $this->query()->knownCodes(MtsCatalogKind::Indicator, self::CODES));
    }

    private function alias(MtsCatalogKind $kind, string $code): void
    {
        $this->connection()->insert('encounter_mts_alias', [
            'kind' => $kind->value,
            'code' => $code,
            'label' => $code,
            'target_code' => 'kp_ziel',
            'created_at' => '2026-11-01 08:00:00',
        ]);
    }

    private function query(): MtsCatalogFirstSeenQuery
    {
        return self::getContainer()->get(MtsCatalogFirstSeenQuery::class);
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
