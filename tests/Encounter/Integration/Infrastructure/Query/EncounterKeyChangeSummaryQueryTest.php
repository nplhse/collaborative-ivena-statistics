<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Integration\Infrastructure\Query;

use App\Allocation\Domain\Entity\Hospital;
use App\Encounter\Contract\KeyChange\KeyChangeFigures;
use App\Encounter\Contract\KeyChange\KeyChangeFiguresProviderInterface;
use App\Encounter\Infrastructure\Query\EncounterKeyChangeSummaryQuery;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportType;
use App\Tests\Support\Encounter\EncounterDataFixtures;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * What the key change page counts (ADR 027) for hospital H: three visits from two encounter imports, plus an
 * allocation import that is no encounter import; the other hospital has one visit and one encounter import.
 * The figures of the schemas come from stubbed providers here.
 */
#[ResetDatabase]
final class EncounterKeyChangeSummaryQueryTest extends KernelTestCase
{
    use EncounterDataFixtures;
    use Factories;

    private Hospital $hospital;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->hospital = $this->encounterHospital();
        $first = $this->encounterImport($this->hospital, 'first');
        $second = $this->encounterImport($this->hospital, 'second');
        $this->encounterImport($this->hospital, 'allocations', ImportType::ALLOCATION);
        $this->markAsEncounterImport($first);
        $this->markAsEncounterImport($second);
        $this->insertTestVisitsOn($this->hospital, $first, ['2026-10-12', '2026-10-13']);
        $this->insertTestVisitsOn($this->hospital, $second, ['2026-10-14']);

        $other = $this->encounterHospital();
        $otherImport = $this->encounterImport($other, 'other');
        $this->markAsEncounterImport($otherImport);
        $this->insertTestVisitsOn($other, $otherImport, ['2026-10-12']);
    }

    public function testEncountersAndEncounterImportsOfTheHospitalAreCounted(): void
    {
        $summary = $this->query()->forHospital($this->hospitalId());

        self::assertSame(['encounters' => 3, 'imports' => 2], ['encounters' => $summary['encounters'], 'imports' => $summary['imports']]);
    }

    /**
     * @return iterable<string, array{?bool, bool}>
     */
    public static function keyStates(): iterable
    {
        yield 'no key state yet' => [null, false];
        yield 'key state without key change' => [false, false];
        yield 'key change in progress' => [true, true];
    }

    #[DataProvider('keyStates')]
    public function testTheKeyStateTellsWhetherAKeyChangeIsInProgress(?bool $inProgress, bool $expected): void
    {
        $this->keyState($inProgress);

        $summary = $this->query()->forHospital($this->hospitalId());

        self::assertSame($expected, $summary['key_change_in_progress']);
    }

    public function testLinksAndDecisionsOfAllSchemasAreAdded(): void
    {
        $query = new EncounterKeyChangeSummaryQuery($this->connection(), [
            $this->figures(new KeyChangeFigures(links: 4, decisions: 1)),
            $this->figures(new KeyChangeFigures(links: 2, decisions: 3)),
        ]);

        $summary = $query->forHospital($this->hospitalId());

        self::assertSame(['links' => 6, 'decisions' => 4], ['links' => $summary['links'], 'decisions' => $summary['decisions']]);
    }

    public function testWithoutSchemaFiguresLinksAndDecisionsAreZero(): void
    {
        $query = new EncounterKeyChangeSummaryQuery($this->connection());

        $summary = $query->forHospital($this->hospitalId());

        self::assertSame(['links' => 0, 'decisions' => 0], ['links' => $summary['links'], 'decisions' => $summary['decisions']]);
    }

    private function figures(KeyChangeFigures $figures): KeyChangeFiguresProviderInterface
    {
        $provider = $this->createStub(KeyChangeFiguresProviderInterface::class);
        $provider->method('figuresForHospital')->willReturn($figures);

        return $provider;
    }

    private function markAsEncounterImport(Import $import): void
    {
        $this->connection()->executeStatement(
            "INSERT INTO encounter_import (import_id, exchange_schema, key_generation, confirmed_at) VALUES (?, 'test_visit', 1, '2026-10-12 12:00:00')",
            [$import->getId()],
        );
    }

    /**
     * No row for null, as before the first upload.
     */
    private function keyState(?bool $inProgress): void
    {
        if (null === $inProgress) {
            return;
        }

        $this->connection()->executeStatement(
            "INSERT INTO encounter_key_state (hospital_id, key_generation, retired_check_values, key_change_in_progress, created_at) VALUES (?, 1, '[]', ?, '2026-10-12 12:00:00')",
            [$this->hospitalId(), $inProgress],
            [1 => ParameterType::BOOLEAN],
        );
    }

    private function hospitalId(): int
    {
        return (int) $this->hospital->getId();
    }

    private function query(): EncounterKeyChangeSummaryQuery
    {
        $query = self::getContainer()->get(EncounterKeyChangeSummaryQuery::class);
        self::assertInstanceOf(EncounterKeyChangeSummaryQuery::class, $query);

        return $query;
    }

    private function connection(): Connection
    {
        return $this->encounterEntityManager()->getConnection();
    }
}
