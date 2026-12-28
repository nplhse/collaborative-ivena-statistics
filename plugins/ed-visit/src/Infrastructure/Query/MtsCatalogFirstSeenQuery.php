<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Infrastructure\Query;

use Cois\Plugin\EdVisit\Application\Contract\MtsCatalogFirstSeenReaderInterface;
use Cois\Plugin\EdVisit\Domain\Enum\MtsCatalogKind;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * Reads `ed_visit` and the MTS catalog tables for MtsCatalogFirstSeenWriter and MtsCatalogFirstSeenBackfill (ADR 032).
 */
final readonly class MtsCatalogFirstSeenQuery implements MtsCatalogFirstSeenReaderInterface
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    #[\Override]
    public function storedCodes(MtsCatalogKind $kind): array
    {
        [$initialColumn, $retriageColumn] = MtsCatalogKind::Diagram === $kind
            ? ['mts_diagram', 'retriage_diagram']
            : ['mts_indicator', 'retriage_indicator'];

        // PHP turns a numeric code into an integer key, hence the cast below.
        /** @var array<array-key, string> $rows */
        $rows = $this->connection->fetchAllKeyValue(\sprintf(
            'SELECT code, MIN(created_at) FROM (SELECT %1$s AS code, created_at FROM ed_visit WHERE %1$s IS NOT NULL UNION ALL SELECT %2$s, created_at FROM ed_visit WHERE %2$s IS NOT NULL) AS codes GROUP BY code ORDER BY code',
            $initialColumn,
            $retriageColumn,
        ));

        $codes = [];
        foreach ($rows as $code => $createdAt) {
            $codes[(string) $code] = new \DateTimeImmutable($createdAt);
        }

        return $codes;
    }

    #[\Override]
    public function knownCodes(MtsCatalogKind $kind, array $codes): array
    {
        /** @var list<string> $known */
        $known = $this->connection->fetchFirstColumn(
            \sprintf('SELECT code FROM %s WHERE code IN (:codes) UNION SELECT code FROM encounter_mts_alias WHERE kind = :kind AND code IN (:codes)', MtsCatalogKind::Diagram === $kind ? 'encounter_mts_diagram' : 'encounter_mts_indicator'),
            ['codes' => $codes, 'kind' => $kind->value],
            ['codes' => ArrayParameterType::STRING],
        );

        return $known;
    }
}
