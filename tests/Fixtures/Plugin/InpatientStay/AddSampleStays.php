<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Plugin\InpatientStay;

use App\DataFixtures\SampleData\Application\Event\SampleDataGenerated;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Sample data derived from the data of the application (ADR 061): about every third synthetic allocation of the event
 * becomes a stay of one to ten days, admitted when the patient arrives.
 *
 * The choice and the length depend only on the seed and the allocation. The fingerprint is unique per hospital, so the
 * listener can run again and completes an interrupted run. The stays belong to the import of their allocation and
 * disappear with it. They have no encounter, because the application has no synthetic encounters.
 */
#[AsEventListener]
final readonly class AddSampleStays
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    public function __invoke(SampleDataGenerated $event): void
    {
        $created = $this->connection->executeStatement(
            <<<'SQL'
            INSERT INTO test_inpatient_stay (hospital_id, key_generation, import_id, stay_fingerprint, case_key, admitted_at, discharged_at)
            SELECT hospital_id, 1, import_id, encode(hash, 'hex'), encode(sha256(hash), 'hex'), arrival_at,
                   arrival_at + make_interval(days => 1 + get_byte(hash, 1) % 10)
            FROM (
                SELECT a.hospital_id, a.import_id, a.arrival_at,
                       sha256(convert_to(concat_ws('|', :seed::text, i.file_path, a.created_at, a.arrival_at, a.age), 'UTF8')) AS hash
                FROM allocation a
                JOIN import i ON i.id = a.import_id
                WHERE i.file_path LIKE 'synthetic/%'
                  AND a.hospital_id IN (:hospitals)
                  AND a.created_at >= :from AND a.created_at < :until
            ) AS allocations
            WHERE get_byte(hash, 0) % 3 = 0
            ON CONFLICT (hospital_id, key_generation, stay_fingerprint) DO NOTHING
            SQL,
            [
                'seed' => $event->seed,
                'hospitals' => $event->hospitalIds,
                'from' => $event->firstDay,
                'until' => $event->lastDay->modify('+1 day'),
            ],
            [
                'hospitals' => ArrayParameterType::INTEGER,
                'from' => Types::DATETIME_IMMUTABLE,
                'until' => Types::DATETIME_IMMUTABLE,
            ],
        );

        $event->output->writeln(sprintf('Inpatient stays: %d created.', $created));
    }
}
