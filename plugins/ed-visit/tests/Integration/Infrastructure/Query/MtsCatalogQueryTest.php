<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Tests\Integration\Infrastructure\Query;

use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use Cois\Plugin\EdVisit\Domain\Enum\MtsCatalogKind;
use Cois\Plugin\EdVisit\Domain\Enum\MtsCatalogStatus;
use Cois\Plugin\EdVisit\Infrastructure\Query\MtsCatalogQuery;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * The raw catalog rows `MtsCatalogQuery` reads for `MtsCatalog` (ADR 032, #1942). How `MtsCatalog` resolves codes is
 * in `MtsCatalogTest`; the endpoint of the data preparation tool in `MtsCatalogForDataPrepControllerTest`.
 *
 * The seeded catalog (40 diagrams, 70 indicators) is removed first, so the fixture is the whole catalog:
 * - diagrams: `thoraxschmerz` (curated), `atemnot` (provisional, no English name), `brustschmerz` (merged into
 *   `thoraxschmerz`);
 * - indicators: `heiss` (curated), `akuter_schmerz` (curated);
 * - aliases: diagrams `brustschmerz` and `brust` → `thoraxschmerz`, indicator `sehr_heiss` → `heiss`;
 * - assignments: `thoraxschmerz` with `heiss` and `akuter_schmerz`, `atemnot` with `heiss`.
 */
#[CoversClass(MtsCatalogQuery::class)]
final class MtsCatalogQueryTest extends DatabaseKernelTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $connection = $this->connection();
        $connection->executeStatement('DELETE FROM encounter_plausibility_area_diagram');
        $connection->executeStatement('DELETE FROM encounter_mts_diagram');
        $connection->executeStatement('DELETE FROM encounter_mts_indicator');
        $thoraxschmerz = $this->entry('encounter_mts_diagram', 'thoraxschmerz', 'Thoraxschmerz', 'Chest pain', MtsCatalogStatus::Curated);
        $atemnot = $this->entry('encounter_mts_diagram', 'atemnot', 'Atemnot', null, MtsCatalogStatus::Provisional);
        $this->entry('encounter_mts_diagram', 'brustschmerz', 'Brustschmerz', 'Breast pain', MtsCatalogStatus::Merged);
        $heiss = $this->entry('encounter_mts_indicator', 'heiss', 'Heiß', 'Hot', MtsCatalogStatus::Curated);
        $akuterSchmerz = $this->entry('encounter_mts_indicator', 'akuter_schmerz', 'Akuter Schmerz', 'Acute pain', MtsCatalogStatus::Curated);
        $this->alias(MtsCatalogKind::Diagram, 'brustschmerz', 'thoraxschmerz');
        $this->alias(MtsCatalogKind::Diagram, 'brust', 'thoraxschmerz');
        $this->alias(MtsCatalogKind::Indicator, 'sehr_heiss', 'heiss');
        $this->assignment($thoraxschmerz, $heiss);
        $this->assignment($thoraxschmerz, $akuterSchmerz);
        $this->assignment($atemnot, $heiss);
    }

    public function testDiagramsIncludeMergedOnesOrderedByCode(): void
    {
        $entries = $this->query()->entries(MtsCatalogKind::Diagram);

        self::assertSame([
            ['code' => 'atemnot', 'german_name' => 'Atemnot', 'english_name' => null, 'status' => MtsCatalogStatus::Provisional],
            ['code' => 'brustschmerz', 'german_name' => 'Brustschmerz', 'english_name' => 'Breast pain', 'status' => MtsCatalogStatus::Merged],
            ['code' => 'thoraxschmerz', 'german_name' => 'Thoraxschmerz', 'english_name' => 'Chest pain', 'status' => MtsCatalogStatus::Curated],
        ], $entries);
    }

    public function testIndicatorsComeFromTheirOwnTable(): void
    {
        $entries = $this->query()->entries(MtsCatalogKind::Indicator);

        self::assertSame([
            ['code' => 'akuter_schmerz', 'german_name' => 'Akuter Schmerz', 'english_name' => 'Acute pain', 'status' => MtsCatalogStatus::Curated],
            ['code' => 'heiss', 'german_name' => 'Heiß', 'english_name' => 'Hot', 'status' => MtsCatalogStatus::Curated],
        ], $entries);
    }

    public function testAliasesAreReadPerKindOrderedByCode(): void
    {
        $query = $this->query();

        $diagramAliases = $query->aliases(MtsCatalogKind::Diagram);
        $indicatorAliases = $query->aliases(MtsCatalogKind::Indicator);

        self::assertSame(['brust' => 'thoraxschmerz', 'brustschmerz' => 'thoraxschmerz'], $diagramAliases);
        self::assertSame(['sehr_heiss' => 'heiss'], $indicatorAliases);
    }

    public function testAssignmentsAreOrderedByDiagramAndIndicator(): void
    {
        $assignments = $this->query()->assignments();

        self::assertSame([
            ['diagram' => 'atemnot', 'indicator' => 'heiss'],
            ['diagram' => 'thoraxschmerz', 'indicator' => 'akuter_schmerz'],
            ['diagram' => 'thoraxschmerz', 'indicator' => 'heiss'],
        ], $assignments);
    }

    private function entry(string $table, string $code, string $germanName, ?string $englishName, MtsCatalogStatus $status): int
    {
        return (int) $this->connection()->fetchOne(
            \sprintf("INSERT INTO %s (code, german_name, english_name, source, status, created_at) VALUES (?, ?, ?, 'manual', ?, '2026-11-01 08:00:00') RETURNING id", $table),
            [$code, $germanName, $englishName, $status->value],
        );
    }

    private function alias(MtsCatalogKind $kind, string $code, string $target): void
    {
        $this->connection()->insert('encounter_mts_alias', [
            'kind' => $kind->value,
            'code' => $code,
            'label' => $code,
            'target_code' => $target,
            'created_at' => '2026-11-01 08:00:00',
        ]);
    }

    private function assignment(int $diagramId, int $indicatorId): void
    {
        $this->connection()->insert('encounter_mts_diagram_indicator', [
            'diagram_id' => $diagramId,
            'indicator_id' => $indicatorId,
            'created_at' => '2026-11-01 08:00:00',
        ]);
    }

    private function query(): MtsCatalogQuery
    {
        return self::getContainer()->get(MtsCatalogQuery::class);
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
