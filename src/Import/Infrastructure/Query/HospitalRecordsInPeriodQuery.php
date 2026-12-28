<?php

declare(strict_types=1);

namespace App\Import\Infrastructure\Query;

use App\Import\Application\Contracts\HospitalRecordsInPeriodReaderInterface;
use App\Import\Application\DTO\HospitalRecordsInPeriod;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;

/** Counts the records of a hospital in a period, to recognise rows that are already imported (#3448). */
final readonly class HospitalRecordsInPeriodQuery implements HospitalRecordsInPeriodReaderInterface
{
    public function __construct(private Connection $connection)
    {
    }

    #[\Override]
    public function count(int $hospitalId, \DateTimeImmutable $firstDay, \DateTimeImmutable $lastDay): HospitalRecordsInPeriod
    {
        /** @var array{records: int|string, first_import: int|string|null, last_import: int|string|null} $row */
        $row = $this->connection->fetchAssociative(
            <<<'SQL'
SELECT COUNT(*) AS records, MIN(import_id) AS first_import, MAX(import_id) AS last_import
FROM (
    SELECT import_id FROM allocation WHERE hospital_id = :hospital AND created_at >= :from AND created_at < :until
    UNION ALL
    SELECT import_id FROM mci_case WHERE hospital_id = :hospital AND created_at >= :from AND created_at < :until
) records
SQL,
            [
                'hospital' => $hospitalId,
                'from' => $firstDay->setTime(0, 0),
                'until' => $lastDay->setTime(0, 0)->modify('+1 day'),
            ],
            ['hospital' => Types::INTEGER, 'from' => Types::DATETIME_IMMUTABLE, 'until' => Types::DATETIME_IMMUTABLE],
        );

        return new HospitalRecordsInPeriod(
            (int) $row['records'],
            null !== $row['first_import'] && $row['first_import'] === $row['last_import'] ? (int) $row['first_import'] : null,
        );
    }
}
