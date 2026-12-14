<?php

declare(strict_types=1);

namespace App\Tests\DataFixtures\Support;

use App\Allocation\Domain\Entity\Hospital;
use App\DataFixtures\FixtureVolume;
use App\DataFixtures\FixtureVolumeResolver;
use App\DataFixtures\Generator\Application\SyntheticImportMarker;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Reads what the generator tests arrange and check: hospitals, imports and row counts, and the configured volume.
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

    /**
     * The hospital freshly from the database: generators read its relations, which a cleared entity manager reloads.
     */
    private function hospital(int $id): Hospital
    {
        /** @var EntityManagerInterface $entityManager */
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        $hospital = $entityManager->find(Hospital::class, $id);
        self::assertInstanceOf(Hospital::class, $hospital);

        return $hospital;
    }

    /**
     * The volume of the configured preset, `minimal` in tests.
     */
    private function volume(): FixtureVolume
    {
        /** @var FixtureVolumeResolver $resolver */
        $resolver = self::getContainer()->get(FixtureVolumeResolver::class);

        return $resolver->resolve();
    }

    /**
     * The generated import of a hospital and month, whatever its seed and pattern source; 0 when there is none.
     *
     * @param string $type {@see SyntheticImportMarker::ALLOCATIONS} or {@see SyntheticImportMarker::CLOSURES}
     */
    private function importId(string $type, string $publicId, string $month): int
    {
        return (int) $this->connection()->fetchOne('SELECT id FROM import WHERE file_path LIKE :marker', ['marker' => SyntheticImportMarker::likeAnySeed($type, $publicId, $month)]);
    }

    /**
     * Deletes an import with its rows, as if it had never been loaded; derived tables other than the projection
     * are left as they are.
     */
    private function deleteImport(int $importId): void
    {
        foreach (['allocation_stats_projection WHERE import_id', 'mci_case WHERE import_id', 'allocation WHERE import_id', 'closure_interval WHERE import_id', 'import WHERE id'] as $where) {
            $this->connection()->executeStatement(\sprintf('DELETE FROM %s = :id', $where), ['id' => $importId]);
        }
    }

    /**
     * Every upload day has the global KPI row of its imports, and no KPI row counts imports of another day.
     */
    private function assertKpisMatchTheUploads(string $message): void
    {
        $uploads = $this->connection()->fetchAllKeyValue('SELECT CAST(created_at AS date) AS day, SUM(row_count) FROM import GROUP BY 1 ORDER BY 1');
        $kpis = $this->connection()->fetchAllKeyValue('SELECT date, records_total FROM kpi_daily WHERE hospital_id IS NULL ORDER BY date');

        self::assertGreaterThan(1, \count($uploads), 'imports are spread over several upload days');
        self::assertEquals($uploads, $kpis, $message);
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
