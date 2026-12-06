<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Infrastructure\Query;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;

/**
 * The last carry-over of match decisions of an import for its detail page (ADR 050, #2108).
 */
final readonly class MatchCarryOverReportQuery
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * @return array{restoredAt: ?\DateTimeImmutable, restored: int, dropped: int, ambiguous: int}|null null when the
     *                                                                                                  import has none
     */
    public function forImport(int $importId): ?array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT restored_at, restored, dropped, ambiguous FROM encounter_match_carry_over WHERE import_id = :import',
            ['import' => $importId],
            ['import' => Types::INTEGER],
        );
        if (false === $row) {
            return null;
        }

        return [
            'restoredAt' => null === $row['restored_at'] ? null : new \DateTimeImmutable((string) $row['restored_at']),
            'restored' => (int) $row['restored'],
            'dropped' => (int) $row['dropped'],
            'ambiguous' => (int) $row['ambiguous'],
        ];
    }
}
