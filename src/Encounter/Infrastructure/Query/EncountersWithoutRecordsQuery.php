<?php

declare(strict_types=1);

namespace App\Encounter\Infrastructure\Query;

use App\Encounter\Application\Contract\EncountersWithoutRecordsReaderInterface;
use App\Encounter\Infrastructure\Cleanup\NoRecordCondition;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * @psalm-suppress UnusedClass Wired as the only implementation of EncountersWithoutRecordsReaderInterface.
 */
final readonly class EncountersWithoutRecordsQuery implements EncountersWithoutRecordsReaderInterface
{
    /** @psalm-suppress PossiblyUnusedMethod Autowired. */
    public function __construct(
        private Connection $connection,
    ) {
    }

    #[\Override]
    public function encounterIds(?array $among = null): array
    {
        if ([] === $among) {
            return [];
        }

        $noRecord = NoRecordCondition::sql($this->connection);

        /**
         * @psalm-suppress TaintedInput $noRecord is built from the catalog (NoRecordCondition): table names from
         *                 regclass::text and columns from quote_ident(), both quoted by PostgreSQL.
         */
        $ids = $this->connection->fetchFirstColumn(
            'SELECT e.id FROM encounter e WHERE '.$noRecord.(null === $among ? '' : ' AND e.id IN (:ids)').' ORDER BY e.id',
            ['ids' => $among ?? []],
            ['ids' => ArrayParameterType::INTEGER],
        );

        return array_map(intval(...), $ids);
    }
}
