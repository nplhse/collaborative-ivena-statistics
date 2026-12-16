<?php

declare(strict_types=1);

namespace App\Allocation\Infrastructure\Query\FreeText;

use App\Allocation\Application\Contracts\HospitalCatalogReaderInterface;
use App\Allocation\Application\FreeText\Referring\HospitalCatalog;
use Doctrine\DBAL\Connection;

/**
 * All catalog hospitals with name and address city, for the referring hospital strategies (ADR 054, section 7).
 *
 * @psalm-suppress UnusedClass Wired via HospitalCatalogReaderInterface autowiring.
 */
final readonly class HospitalCatalogQuery implements HospitalCatalogReaderInterface
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    #[\Override]
    public function catalog(): HospitalCatalog
    {
        /** @var list<array{id: int|string, name: string, city: string|null}> $rows */
        $rows = $this->connection->fetchAllAssociative('SELECT id, name, address_city AS city FROM hospital ORDER BY id');

        return new HospitalCatalog(array_map(
            static fn (array $row): array => ['id' => (int) $row['id'], 'name' => $row['name'], 'city' => $row['city']],
            $rows,
        ));
    }
}
