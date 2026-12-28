<?php

declare(strict_types=1);

namespace App\DataFixtures\Generator\Infrastructure\Query;

use App\Allocation\Domain\Entity\IndicationNormalized;
use App\Allocation\Domain\Entity\IndicationRaw;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Reads the reference catalog rows the data generator samples from, in a stable order so the same catalog content
 * gives the same rows.
 */
final readonly class GeneratorCatalogQuery
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * The first row of a catalog type by name (and public id where the type has one), or null when it has no rows.
     *
     * @param class-string $class
     */
    public function firstId(string $class): ?int
    {
        $metadata = $this->entityManager->getClassMetadata($class);
        $order = $metadata->hasField('publicId') ? 'name, public_id' : 'name';
        $id = $this->entityManager->getConnection()->fetchOne(\sprintf('SELECT id FROM %s ORDER BY %s LIMIT 1', $metadata->getTableName(), $order));

        return false === $id || null === $id ? null : (int) $id;
    }

    /**
     * @param class-string $class
     *
     * @return list<array{id: int, name: string}>
     */
    public function names(string $class): array
    {
        /** @var list<array{id: int|string, name: string}> $rows */
        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            \sprintf('SELECT id, name FROM %s ORDER BY name, public_id', $this->entityManager->getClassMetadata($class)->getTableName()),
        );

        return array_map(static fn (array $row): array => ['id' => (int) $row['id'], 'name' => $row['name']], $rows);
    }

    /**
     * @return list<array{normalized_name: string, owner_id: int}>
     */
    public function aliases(string $table, string $foreignKey): array
    {
        /** @var list<array{normalized_name: string, owner_id: int|string}> $rows */
        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            \sprintf('SELECT normalized_name, %s AS owner_id FROM %s ORDER BY normalized_name', $foreignKey, $table),
        );

        return array_map(static fn (array $row): array => ['normalized_name' => $row['normalized_name'], 'owner_id' => (int) $row['owner_id']], $rows);
    }

    /**
     * @return list<array{id: int, code: string, name: string}>
     */
    public function normalizedIndications(): array
    {
        /** @var list<array{id: int|string, code: int|string, name: string}> $rows */
        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            \sprintf('SELECT id, code, name FROM %s ORDER BY code, name, public_id', $this->entityManager->getClassMetadata(IndicationNormalized::class)->getTableName()),
        );

        return array_map(static fn (array $row): array => ['id' => (int) $row['id'], 'code' => (string) $row['code'], 'name' => $row['name']], $rows);
    }

    /**
     * Raw indications that are mapped to a normalized one.
     *
     * @return list<array{id: int, normalized_id: int, name: string}>
     */
    public function mappedRawIndications(): array
    {
        /** @var list<array{id: int|string, normalized_id: int|string, name: string}> $rows */
        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            \sprintf('SELECT id, normalized_id, name FROM %s WHERE normalized_id IS NOT NULL ORDER BY name, public_id', $this->entityManager->getClassMetadata(IndicationRaw::class)->getTableName()),
        );

        return array_map(static fn (array $row): array => ['id' => (int) $row['id'], 'normalized_id' => (int) $row['normalized_id'], 'name' => $row['name']], $rows);
    }
}
