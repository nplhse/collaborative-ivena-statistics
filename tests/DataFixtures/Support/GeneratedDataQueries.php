<?php

declare(strict_types=1);

namespace App\Tests\DataFixtures\Support;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Reads what the generator tests arrange and check: hospitals, imports and row counts.
 *
 * @phpstan-require-extends KernelTestCase
 */
trait GeneratedDataQueries
{
    /**
     * Participating hospitals with an owner and without any import, so a run can generate them.
     *
     * @return list<int>
     */
    private function hospitalsWithoutData(int $count): array
    {
        $ids = $this->ids('SELECT h.id FROM hospital h WHERE h.is_participating AND h.owner_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM import i WHERE i.hospital_id = h.id) ORDER BY h.id LIMIT '.$count);
        self::assertCount($count, $ids);

        return $ids;
    }

    private function publicId(int $hospital): string
    {
        return (string) $this->connection()->fetchOne('SELECT public_id FROM hospital WHERE id = :id', ['id' => $hospital]);
    }

    private function rows(string $table, int $hospital): int
    {
        return (int) $this->connection()->fetchOne(\sprintf('SELECT COUNT(*) FROM %s WHERE hospital_id = :id', $table), ['id' => $hospital]);
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return list<int>
     */
    private function ids(string $sql, array $params = []): array
    {
        return array_map(intval(...), $this->connection()->fetchFirstColumn($sql, $params));
    }

    private function connection(): Connection
    {
        /** @var Connection $connection */
        $connection = self::getContainer()->get(Connection::class);

        return $connection;
    }
}
