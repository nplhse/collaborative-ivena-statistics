<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Infrastructure\ClosureAnalytics;

use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\Exception\AbortMigration;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * #3507: the compact layout stores some values once per population and calculates others. Rows that contradict this
 * must stop the migration; it would change them without a notice otherwise.
 */
final class CompactClosureVolumeMigrationTest extends DatabaseKernelTestCase
{
    private const string MIGRATION = 'DoctrineMigrations\\Version20261230230359';

    private Connection $connection;

    private AbstractMigration $migration;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = self::getContainer()->get(Connection::class);
        $dependencyFactory = self::getContainer()->get('doctrine.migrations.dependency_factory');
        self::assertInstanceOf(DependencyFactory::class, $dependencyFactory);
        $dependencyFactory->getMigrationRepository()->getMigrations();
        $factory = $dependencyFactory->getMigrationFactory();

        // Back to the former layout, with two hours of one population.
        $down = $factory->createVersion(self::MIGRATION);
        $down->down(new Schema());
        $this->execute($down);
        foreach (['10', '11'] as $hour) {
            $this->connection->insert('closure_volume_population_hour', [
                'event_id' => 1,
                'scope' => 'department',
                'hospital_id' => 7,
                'speciality_id' => 2,
                'department_id' => 3,
                'bucket_start' => "2026-06-02 {$hour}:00:00",
                'emergency_bucket_end' => '2026-06-02 '.((int) $hour + 1).':00:00',
                'emergency_in_closure' => 'true',
                'emergency_observed_area' => 2,
                'emergency_expected_area' => 1.5,
                'emergency_observed_hospital' => 9,
                'emergency_expected_hospital' => 7.1,
                'emergency_evaluable_seconds' => 3600,
                'emergency_bucket_seconds' => 3600,
                'emergency_reference_slot_count' => 8,
                'emergency_blocked_slot_count' => 0,
                'emergency_reference_assignment_count' => 12,
                'emergency_reference_mode' => 'weekday_hour',
                'emergency_influenced' => 'false',
                'emergency_quality' => 'reliable',
                'emergency_closure_relevance' => 'closed',
                'emergency_closed_department_count' => 1,
                'emergency_provisional' => 'false',
                'emergency_reference_cutoff' => '2026-06-02 10:00:00',
            ]);
        }
        $this->migration = $factory->createVersion(self::MIGRATION);
    }

    public function testConsistentRowsKeepTheirValues(): void
    {
        $values = 'SELECT bucket_start, observed_area, expected_area, expected_hospital, quality, closure_relevance FROM closure_volume_hour ORDER BY bucket_start';
        $before = $this->connection->fetchAllAssociative($values);

        $this->migration->up(new Schema());
        $this->execute($this->migration);

        self::assertCount(2, $before);
        self::assertSame($before, $this->connection->fetchAllAssociative($values));
    }

    #[TestWith(["emergency_closure_relevance = 'partial'"], 'relevance differs between hours')]
    #[TestWith(["emergency_reference_cutoff = '2026-06-02 08:00:00'"], 'cutoff differs between hours')]
    #[TestWith(["emergency_provisional = TRUE, emergency_provisional_reason = 'awaiting_closures'"], 'only one hour is provisional')]
    #[TestWith(['emergency_observed_area = 2.5'], 'fractional count')]
    #[TestWith(['emergency_expected_area = 9.9'], 'expected volume does not follow from the counters')]
    #[TestWith(["emergency_quality = 'limited'"], 'quality contradicts the reference mode')]
    public function testContradictingRowsStopTheMigration(string $change): void
    {
        $this->connection->executeStatement("UPDATE closure_volume_population_hour SET {$change} WHERE bucket_start = '2026-06-02 11:00:00'");

        $this->expectException(AbortMigration::class);
        $this->expectExceptionMessageIsOrContains('(hospital: number of events): 7: 1.');

        $this->migration->up(new Schema());
    }

    private function execute(AbstractMigration $migration): void
    {
        foreach ($migration->getSql() as $query) {
            $this->connection->executeStatement($query->getStatement());
        }
    }
}
