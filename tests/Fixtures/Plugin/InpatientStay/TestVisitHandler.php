<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Plugin\InpatientStay;

use App\Encounter\Contract\Import\EncounterRecordRow;
use App\Encounter\Contract\Import\EncounterRowError;
use App\Encounter\Contract\Import\ReprocessingSchemaHandlerInterface;
use App\Encounter\Contract\Import\RowError;
use App\Encounter\Contract\Import\RowMappingResult;
use App\Encounter\Contract\Import\SchemaWriteContext;
use App\Encounter\Contract\Import\SchemaWriteResult;
use App\Encounter\Contract\Schema\EncounterField;
use App\Encounter\Domain\Enum\Gender;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;

/**
 * Handler of the test-only schema `test_visit` (#2714): every new visit creates its encounter, like a shipped schema
 * that creates encounters (ADR 037). A visit is identified by its fingerprint per hospital and key generation; a known
 * fingerprint is a duplicate and inserts nothing. Reprocessing keeps the encounter of a visit still in the file, takes
 * the file's arrival and removes the visits no longer in it (their encounters stay for the core cleanup). Visits get no
 * allocation here: tests link them through EncounterAllocationAssignmentsInterface.
 */
final readonly class TestVisitHandler implements ReprocessingSchemaHandlerInterface
{
    private const string HMAC = '/^[0-9a-f]{64}$/';

    public function __construct(
        private Connection $connection,
        private ClockInterface $clock,
    ) {
    }

    #[\Override]
    public function schema(): string
    {
        return TestVisitDimension::SCHEMA;
    }

    #[\Override]
    public function createsEncounters(): bool
    {
        return true;
    }

    #[\Override]
    public function mapRow(int $line, array $fields, array $cells): RowMappingResult
    {
        if (\count($cells) !== \count($fields)) {
            return RowMappingResult::rejected([new RowError('*', EncounterRowError::ColumnCount)]);
        }

        $values = array_combine(array_map(static fn (EncounterField $field): string => $field->name, $fields), $cells);
        $errors = [];
        foreach (['visit_fingerprint', 'case_key'] as $field) {
            if ('' === $values[$field]) {
                $errors[] = new RowError($field, EncounterRowError::Required);
            } elseif (1 !== preg_match(self::HMAC, $values[$field])) {
                $errors[] = new RowError($field, EncounterRowError::InvalidFormat);
            }
        }

        // A row without arrival is no visit (like a visit that was never assessed) and is skipped, not rejected.
        if ('' === $values['arrived_at']) {
            return RowMappingResult::skipped();
        }

        $arrivedAt = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $values['arrived_at'], new \DateTimeZone('Europe/Berlin'));
        if (false === $arrivedAt || $arrivedAt->format('Y-m-d\TH:i') !== $values['arrived_at']) {
            $errors[] = new RowError('arrived_at', EncounterRowError::InvalidFormat);
        }

        $age = filter_var($values['age'], \FILTER_VALIDATE_INT);
        if (false === $age) {
            $errors[] = new RowError('age', '' === $values['age'] ? EncounterRowError::Required : EncounterRowError::InvalidFormat);
        } elseif ($age < 0 || $age > 130) {
            $errors[] = new RowError('age', EncounterRowError::OutOfRange);
        }

        $gender = Gender::tryFrom($values['gender']);
        if (!$gender instanceof Gender) {
            $errors[] = new RowError('gender', '' === $values['gender'] ? EncounterRowError::Required : EncounterRowError::InvalidCode);
        }

        if ([] !== $errors || false === $arrivedAt || false === $age || !$gender instanceof Gender) {
            /* @var non-empty-list<RowError> $errors */
            return RowMappingResult::rejected($errors);
        }

        return RowMappingResult::valid(new TestVisitRow($values['visit_fingerprint'], $values['case_key'], $arrivedAt, $age, $gender));
    }

    #[\Override]
    public function write(SchemaWriteContext $context, array $rows): SchemaWriteResult
    {
        return $this->writeRows($context, $rows, []);
    }

    #[\Override]
    public function reprocess(SchemaWriteContext $context, array $rows): SchemaWriteResult
    {
        /** @var array<string, int|string> $existing encounter id by fingerprint */
        $existing = $this->connection->fetchAllKeyValue('SELECT visit_fingerprint, encounter_id FROM test_visit WHERE import_id = ?', [$context->importId]);
        $inFile = [];
        foreach ($rows as $row) {
            if ($row instanceof TestVisitRow) {
                $inFile[$row->fingerprint] = true;
            }
        }

        foreach (array_diff_key($existing, $inFile) as $fingerprint => $encounterId) {
            $this->connection->executeStatement('DELETE FROM test_visit WHERE import_id = ? AND visit_fingerprint = ?', [$context->importId, (string) $fingerprint]);
        }

        return $this->writeRows($context, $rows, array_map(intval(...), array_intersect_key($existing, $inFile)));
    }

    #[\Override]
    public function removeForImport(int $importId): int
    {
        return (int) $this->connection->executeStatement('DELETE FROM test_visit WHERE import_id = ?', [$importId]);
    }

    /**
     * A visit is an encounter of its own and never waits for one.
     */
    #[\Override]
    public function attach(string $recordId, int $encounterId): bool
    {
        return false;
    }

    /**
     * @param list<EncounterRecordRow> $rows
     * @param array<string, int>       $kept encounter id by fingerprint of visits that stay
     */
    private function writeRows(SchemaWriteContext $context, array $rows, array $kept): SchemaWriteResult
    {
        $inserted = 0;
        $days = [];
        foreach ($rows as $row) {
            if (!$row instanceof TestVisitRow) {
                throw new \LogicException(sprintf('The test_visit handler got a row of %s.', $row::class));
            }

            if (isset($kept[$row->fingerprint])) {
                $this->connection->executeStatement('UPDATE test_visit SET arrived_at = ? WHERE encounter_id = ?', [$row->arrivedAt->format('Y-m-d H:i:s'), $kept[$row->fingerprint]]);
                $this->connection->executeStatement(
                    'UPDATE encounter SET anchor_at = ?, age = ?, gender = ? WHERE id = ?',
                    [$row->arrivedAt->format('Y-m-d H:i:s'), $row->age, $row->gender->value, $kept[$row->fingerprint]],
                );
            } elseif (!$this->insertIfNew($context, $row)) {
                continue;
            }

            ++$inserted;
            $days[$row->arrivedAt->format('Y-m-d')] = true;
        }

        $days = array_map(strval(...), array_keys($days));
        sort($days);

        return new SchemaWriteResult($inserted, $days);
    }

    /**
     * A known fingerprint inserts nothing. Tests write from one session, so the check before the insert is enough; the
     * unique index `uniq_test_visit` is the last guard.
     */
    private function insertIfNew(SchemaWriteContext $context, TestVisitRow $row): bool
    {
        $known = $this->connection->fetchOne(
            'SELECT 1 FROM test_visit WHERE hospital_id = ? AND key_generation = ? AND visit_fingerprint = ?',
            [$context->hospitalId, $context->keyGeneration, $row->fingerprint],
        );
        if (false !== $known) {
            return false;
        }

        $arrivedAt = $row->arrivedAt->format('Y-m-d H:i:s');
        $encounterId = (int) $this->connection->fetchOne(
            'INSERT INTO encounter (hospital_id, key_generation, case_key, anchor_at, age, gender, created_at) VALUES (?, ?, ?, ?, ?, ?, ?) RETURNING id',
            [$context->hospitalId, $context->keyGeneration, $row->caseKey, $arrivedAt, $row->age, $row->gender->value, $this->clock->now()->format('Y-m-d H:i:s')],
        );
        $this->connection->executeStatement(
            'INSERT INTO test_visit (hospital_id, key_generation, import_id, encounter_id, visit_fingerprint, arrived_at) VALUES (?, ?, ?, ?, ?, ?)',
            [$context->hospitalId, $context->keyGeneration, $context->importId, $encounterId, $row->fingerprint, $arrivedAt],
        );

        return true;
    }
}
