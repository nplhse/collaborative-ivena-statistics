<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Plugin\HospitalNotes;

use App\DataFixtures\SampleData\Application\Event\SampleDataGenerated;
use Doctrine\DBAL\Connection;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * The smallest sample data of a plugin (ADR 061): the same few notes for every hospital. A note that is already there
 * is not written again, so the listener can run again and completes an interrupted run.
 */
#[AsEventListener]
final readonly class AddSampleNotes
{
    private const array NOTES = [
        'Sample note: the emergency department has a new phone number.',
        'Sample note: the next data upload is planned for the first week of the month.',
    ];

    public function __construct(
        private Connection $connection,
    ) {
    }

    public function __invoke(SampleDataGenerated $event): void
    {
        $created = 0;
        foreach ($event->hospitalIds as $hospitalId) {
            foreach (self::NOTES as $note) {
                $created += (int) $this->connection->executeStatement(
                    'INSERT INTO test_hospital_note (hospital_id, note)
                     SELECT :hospital, :note
                     WHERE NOT EXISTS (SELECT 1 FROM test_hospital_note WHERE hospital_id = :hospital AND note = :note)',
                    ['hospital' => $hospitalId, 'note' => $note],
                );
            }
        }

        $event->output->writeln(sprintf('Hospital notes: %d created.', $created));
    }
}
