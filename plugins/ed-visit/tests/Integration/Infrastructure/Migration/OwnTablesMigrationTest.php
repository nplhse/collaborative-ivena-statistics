<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Tests\Integration\Infrastructure\Migration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\Exception\AbortMigration;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * Migration Version20261206161347 (#2758): the plugin creates its tables itself when the application did not. The test
 * database comes from the migrations of the application, so it is the reference for the tables the plugin creates.
 */
#[ResetDatabase]
final class OwnTablesMigrationTest extends KernelTestCase
{
    private const string NAMESPACE = 'Cois\\Plugin\\EdVisit\\Migrations\\';

    private const string MIGRATION = self::NAMESPACE.'Version20261206161347';

    /** All tables of the plugin, also those of its later migrations. */
    private const string PLUGIN_TABLES = "(c.relname IN ('ed_visit', 'ed_visit_facts', 'encounter_suspected_duplicate') OR c.relname ~ '^encounter_(match|mts|plausibility|validation)')";

    private Connection $connection;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = self::getContainer()->get(Connection::class);
    }

    public function testThePluginCreatesTheSameTablesAndReferenceDataAsTheApplication(): void
    {
        $schema = $this->schema();
        $referenceData = $this->referenceData();
        $this->dropPluginTables();
        self::assertSame([], $this->schema()['columns']);

        foreach ($this->dependencyFactory()->getMigrationPlanCalculator()->getMigrations()->getItems() as $migration) {
            if (str_starts_with((string) $migration->getVersion(), self::NAMESPACE)) {
                $this->execute((string) $migration->getVersion());
            }
        }

        self::assertSame($schema, $this->schema());
        self::assertSame($referenceData, $this->referenceData());
    }

    public function testNothingChangesWhenTheTablesExist(): void
    {
        $migration = $this->migration(self::MIGRATION);

        $migration->up(new Schema());

        self::assertSame([], $migration->getSql());
    }

    public function testAnIncompleteSetOfTablesStopsTheMigration(): void
    {
        $this->connection->executeStatement('DROP TABLE encounter_validation_item');
        $migration = $this->migration(self::MIGRATION);

        $this->expectException(AbortMigration::class);
        $this->expectExceptionMessageIsOrContains('these are missing: encounter_validation_item.');

        $migration->up(new Schema());
    }

    private function dropPluginTables(): void
    {
        /** @var list<string> $tables */
        $tables = $this->connection->fetchFirstColumn(
            "SELECT c.relname FROM pg_class c WHERE c.relnamespace = 'public'::regnamespace AND c.relkind = 'r' AND ".self::PLUGIN_TABLES,
        );
        self::assertCount(18, $tables, 'The 15 tables of the application and the three carry-over tables of the plugin.');

        // CASCADE also drops the view ed_visit_facts.
        $this->connection->executeStatement('DROP TABLE '.implode(', ', $tables).' CASCADE');
    }

    private function execute(string $version): void
    {
        $migration = $this->migration($version);
        $migration->up(new Schema());

        foreach ($migration->getSql() as $query) {
            $this->connection->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
        }
    }

    /** A fresh instance: planned SQL accumulates on the migration object. */
    private function migration(string $version): AbstractMigration
    {
        self::assertTrue($this->dependencyFactory()->getMigrationRepository()->hasMigration($version));

        return $this->dependencyFactory()->getMigrationFactory()->createVersion($version);
    }

    private function dependencyFactory(): DependencyFactory
    {
        $dependencyFactory = self::getContainer()->get('doctrine.migrations.dependency_factory');
        self::assertInstanceOf(DependencyFactory::class, $dependencyFactory);

        return $dependencyFactory;
    }

    /**
     * Without the position of a column: the application added some columns later.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function schema(): array
    {
        $from = "JOIN pg_class c ON c.oid = %s WHERE c.relnamespace = 'public'::regnamespace AND ".self::PLUGIN_TABLES;

        return [
            'columns' => $this->connection->fetchAllAssociative(
                'SELECT c.relname, a.attname, format_type(a.atttypid, a.atttypmod) AS type, a.attnotnull, a.attidentity, pg_get_expr(d.adbin, d.adrelid) AS default_value FROM pg_attribute a LEFT JOIN pg_attrdef d ON d.adrelid = a.attrelid AND d.adnum = a.attnum '
                .\sprintf($from, 'a.attrelid')." AND c.relkind IN ('r', 'v') AND a.attnum > 0 AND NOT a.attisdropped ORDER BY c.relname, a.attname",
            ),
            // PostgreSQL 18 lists NOT NULL as constraints too; the columns above cover it.
            'constraints' => $this->connection->fetchAllAssociative(
                'SELECT c.relname, k.conname, pg_get_constraintdef(k.oid) AS definition FROM pg_constraint k '
                .\sprintf($from, 'k.conrelid')." AND k.contype <> 'n' ORDER BY c.relname, k.conname",
            ),
            'indexes' => $this->connection->fetchAllAssociative(
                'SELECT c.relname, pg_get_indexdef(i.indexrelid) AS definition FROM pg_index i '
                .\sprintf($from, 'i.indrelid').' ORDER BY c.relname, definition',
            ),
        ];
    }

    /**
     * Without ids and creation times, references as codes.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function referenceData(): array
    {
        return array_map($this->connection->fetchAllAssociative(...), [
            'diagrams' => 'SELECT code, german_name, english_name, source, status, first_seen_at, updated_at FROM encounter_mts_diagram ORDER BY code',
            'indicators' => 'SELECT code, german_name, english_name, source, status, first_seen_at, updated_at FROM encounter_mts_indicator ORDER BY code',
            'areas' => 'SELECT code, german_name, english_name, updated_at FROM encounter_plausibility_area ORDER BY code',
            'area codes' => 'SELECT a.code, c.pzc FROM encounter_plausibility_area_code c JOIN encounter_plausibility_area a ON a.id = c.area_id ORDER BY c.pzc',
            'area diagrams' => 'SELECT a.code AS area, d.code AS diagram, r.points FROM encounter_plausibility_area_diagram r JOIN encounter_plausibility_area a ON a.id = r.area_id JOIN encounter_mts_diagram d ON d.id = r.diagram_id ORDER BY a.code, d.code',
            'snapshots' => 'SELECT status, origin, activated_at, retired_at, learned_from, learned_to, eligible_pairs, learning_parameters, report FROM encounter_plausibility_snapshot',
            'snapshot codes' => 'SELECT pzc, area_code FROM encounter_plausibility_snapshot_code ORDER BY pzc',
            'cells' => 'SELECT pzc, area_code, diagram_code, indicator_code, points, source, positives, negatives FROM encounter_plausibility_cell ORDER BY pzc, area_code, diagram_code',
        ]);
    }
}
