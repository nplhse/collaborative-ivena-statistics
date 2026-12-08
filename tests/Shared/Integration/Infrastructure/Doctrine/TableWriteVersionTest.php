<?php

declare(strict_types=1);

namespace App\Tests\Shared\Integration\Infrastructure\Doctrine;

use App\Shared\Infrastructure\Doctrine\TableWriteVersion;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * The write version changes with every kind of write to the table, also before the transaction commits (#1196).
 * Each test runs inside the transaction of the DAMA bundle, like a request that writes and then reads.
 */
#[ResetDatabase]
final class TableWriteVersionTest extends KernelTestCase
{
    private const array TABLE = ['allocation_stats_projection'];

    private Connection $connection;

    private TableWriteVersion $version;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = self::getContainer()->get(Connection::class);
        $this->version = self::getContainer()->get(TableWriteVersion::class);
        $this->insertRow(1);
    }

    public function testStaysTheSameWithoutWrites(): void
    {
        $first = $this->version->of(self::TABLE);

        $this->connection->fetchOne('SELECT COUNT(*) FROM allocation_stats_projection');

        self::assertSame($first, $this->version->of(self::TABLE));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function writes(): iterable
    {
        yield 'insert' => ['INSERT'];
        yield 'update' => ['UPDATE allocation_stats_projection SET age = 50 WHERE id = 1'];
        yield 'delete' => ['DELETE FROM allocation_stats_projection WHERE id = 1'];
        yield 'truncate' => ['TRUNCATE allocation_stats_projection'];
    }

    #[DataProvider('writes')]
    public function testChangesWithEveryWrite(string $statement): void
    {
        $before = $this->version->of(self::TABLE);

        if ('INSERT' === $statement) {
            $this->insertRow(2);
        } else {
            $this->connection->executeStatement($statement);
        }

        self::assertNotSame($before, $this->version->of(self::TABLE));
    }

    public function testIgnoresWritesToOtherTables(): void
    {
        $before = $this->version->of(self::TABLE);

        $this->connection->executeStatement('CREATE TEMPORARY TABLE write_version_other (id int) ON COMMIT DROP');
        $this->connection->executeStatement('INSERT INTO write_version_other (id) VALUES (1)');

        self::assertSame($before, $this->version->of(self::TABLE));
    }

    private function insertRow(int $id): void
    {
        $this->connection->executeStatement(<<<'SQL'
            INSERT INTO allocation_stats_projection (
                id, import_id, hospital_id, state_id, dispatch_area_id,
                speciality_id, department_id, assignment_id,
                created_at, arrival_at,
                created_year, created_quarter, created_month, created_week, created_day, created_weekday, created_hour,
                day_time_bucket_code, shift_bucket_code, transport_time_minutes, urgency_code
            ) VALUES (
                :id, 1, 1, 1, 1,
                1, 1, 1,
                '2025-03-01 08:00:00', '2025-03-01 08:30:00',
                2025, 1, 3, 9, 1, 6, 8,
                1, 1, 30, 1
            )
            SQL, ['id' => $id]);
    }
}
