<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Infrastructure\ClosureAnalytics;

use App\Statistics\ClosureAnalytics\Infrastructure\Entity\ClosureAnalysisCareLevel;
use App\Statistics\ClosureAnalytics\Infrastructure\Entity\ClosureAnalysisInterval;
use App\Statistics\ClosureAnalytics\Infrastructure\Entity\ClosureAnalysisSource;
use App\Statistics\ClosureAnalytics\Infrastructure\Entity\ClosureEvent;
use App\Statistics\ClosureAnalytics\Infrastructure\Entity\ClosureRelationCandidate;
use App\Statistics\ClosureAnalytics\Infrastructure\Entity\ClosureVolumeHour;
use App\Statistics\ClosureAnalytics\Infrastructure\Entity\ClosureVolumePopulation;
use App\Statistics\ClosureAnalytics\Infrastructure\Entity\ClosureVolumePopulationHour;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * #2867: the read-only classes of the closure analysis tables describe the real columns. A column added to, removed
 * from or changed in a table without the class (or the other way round) fails here.
 */
final class ClosureTableClassesTest extends DatabaseKernelTestCase
{
    /**
     * @param class-string $class
     */
    #[DataProvider('classProvider')]
    public function testTheClassDescribesEveryColumnOfItsTable(string $class): void
    {
        self::bootKernel();
        $metadata = self::getContainer()->get(EntityManagerInterface::class)->getClassMetadata($class);
        $table = $metadata->getTableName();

        $database = $this->databaseColumns($table);
        $described = [];
        foreach ($metadata->getFieldNames() as $field) {
            $mapping = $metadata->getFieldMapping($field);
            $described[$mapping->columnName] = $this->describe(
                $mapping->type,
                $mapping->length,
                $mapping->precision,
                $mapping->scale,
                (bool) $mapping->nullable,
            );
        }

        if ($database['isView']) {
            // A view reports every column as nullable, so only names and types are compared.
            $described = array_map(static fn (array $column): array => [...$column, 'nullable' => null], $described);
        }

        ksort($described);
        self::assertSame($database['columns'], $described, $table);
    }

    /**
     * @return iterable<string, array{class-string}>
     */
    public static function classProvider(): iterable
    {
        yield 'closure_analysis_care_level' => [ClosureAnalysisCareLevel::class];
        yield 'closure_analysis_interval' => [ClosureAnalysisInterval::class];
        yield 'closure_analysis_source' => [ClosureAnalysisSource::class];
        yield 'closure_event' => [ClosureEvent::class];
        yield 'closure_relation_candidate' => [ClosureRelationCandidate::class];
        yield 'closure_volume_hour' => [ClosureVolumeHour::class];
        yield 'closure_volume_population' => [ClosureVolumePopulation::class];
        yield 'closure_volume_population_hour' => [ClosureVolumePopulationHour::class];
    }

    /**
     * @return array{isView: bool, columns: array<string, array{type: string, nullable: bool|null}>}
     */
    private function databaseColumns(string $table): array
    {
        $connection = self::getContainer()->get(Connection::class);
        $isView = 'v' === $connection->fetchOne(
            "SELECT relkind FROM pg_class WHERE relname = :table AND relnamespace = 'public'::regnamespace",
            ['table' => $table],
        );

        /** @var list<array{column_name: string, data_type: string, is_nullable: string, character_maximum_length: int|null, numeric_precision: int|null, numeric_scale: int|null}> $rows */
        $rows = $connection->fetchAllAssociative(
            <<<'SQL'
SELECT column_name, data_type, is_nullable, character_maximum_length, numeric_precision, numeric_scale
FROM information_schema.columns
WHERE table_schema = 'public' AND table_name = :table
SQL,
            ['table' => $table],
        );
        self::assertNotSame([], $rows, $table.' does not exist');

        $columns = [];
        foreach ($rows as $row) {
            $type = match ($row['data_type']) {
                'integer' => Types::INTEGER,
                'smallint' => Types::SMALLINT,
                'bigint' => Types::BIGINT,
                'boolean' => Types::BOOLEAN,
                'character varying' => Types::STRING.'('.$row['character_maximum_length'].')',
                'timestamp without time zone' => Types::DATETIME_IMMUTABLE,
                'numeric' => Types::DECIMAL.'('.$row['numeric_precision'].','.$row['numeric_scale'].')',
                default => $row['data_type'],
            };
            $columns[$row['column_name']] = ['type' => $type, 'nullable' => $isView ? null : 'YES' === $row['is_nullable']];
        }
        ksort($columns);

        return ['isView' => $isView, 'columns' => $columns];
    }

    /**
     * @return array{type: string, nullable: bool}
     */
    private function describe(string $type, ?int $length, ?int $precision, ?int $scale, bool $nullable): array
    {
        $type = match ($type) {
            Types::STRING => Types::STRING.'('.($length ?? 255).')',
            Types::DECIMAL => Types::DECIMAL.'('.$precision.','.$scale.')',
            default => $type,
        };

        return ['type' => $type, 'nullable' => $nullable];
    }
}
