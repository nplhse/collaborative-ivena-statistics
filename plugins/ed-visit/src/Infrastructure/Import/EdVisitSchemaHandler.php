<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Infrastructure\Import;

use App\Allocation\Domain\Entity\Hospital;
use App\Encounter\Contract\Import\EncounterRecordRow;
use App\Encounter\Contract\Import\ReprocessingSchemaHandlerInterface;
use App\Encounter\Contract\Import\RowMappingResult;
use App\Encounter\Contract\Import\SchemaWriteContext;
use App\Encounter\Contract\Import\SchemaWriteResult;
use App\Import\Domain\Entity\Import;
use Cois\Plugin\EdVisit\Application\Catalog\MtsCatalogFirstSeenWriter;
use Cois\Plugin\EdVisit\Application\Dimension\EdVisitDimension;
use Cois\Plugin\EdVisit\Application\Import\EdVisitRow;
use Cois\Plugin\EdVisit\Application\Import\EdVisitRowMapper;
use Cois\Plugin\EdVisit\Domain\Enum\MtsCatalogKind;
use Cois\Plugin\EdVisit\Infrastructure\Repository\EncounterRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Schema handler of `ed_visit` (ADR 026, ADR 029): every row is one ED visit and creates its encounter.
 *
 * Inserts new visits row by row (known visits count as duplicates), records suspected duplicates, and
 * turns MTS diagram and indicator codes of the new visits that resolve to nothing into provisional
 * catalog entries (ADR 032, #1157); the visits keep the codes as sent.
 *
 * Until MTS moves into its bundle (#1300) this handler is part of the core and may use Encounter
 * internals; plugins only see the contract (ADR 037).
 *
 * @psalm-suppress UnusedClass Tagged via EncounterSchemaHandlerInterface.
 */
final readonly class EdVisitSchemaHandler implements ReprocessingSchemaHandlerInterface
{
    /** Time anchors closer than this make a new visit with the same case key a suspected duplicate (ADR 029). */
    public const int SUSPECTED_DUPLICATE_WINDOW_MINUTES = 15;

    /** @psalm-suppress PossiblyUnusedMethod Autowired. */
    public function __construct(
        private EntityManagerInterface $entityManager,
        private EdVisitRowMapper $rowMapper,
        private EncounterRepository $encounters,
        private MtsCatalogFirstSeenWriter $firstSeen,
        private ClockInterface $clock,
        private VisitReplacement $replacement,
    ) {
    }

    #[\Override]
    public function schema(): string
    {
        return EdVisitDimension::SCHEMA;
    }

    #[\Override]
    public function createsEncounters(): bool
    {
        return true;
    }

    #[\Override]
    public function mapRow(int $line, array $fields, array $cells): RowMappingResult
    {
        return $this->rowMapper->map($line, $fields, $cells);
    }

    #[\Override]
    public function write(SchemaWriteContext $context, array $rows): SchemaWriteResult
    {
        return $this->writeRows($context, $rows, []);
    }

    /**
     * Reconciles the import's visits by fingerprint (#1300, ADR 029): a visit still in the file keeps its
     * encounter, uid and ED matching history and gets the file's values; visits no longer in the file are
     * removed; new rows are inserted. Suspected duplicates of the import are found again for every visit. The
     * days of all visits of the file are reported, so the matcher reruns for them.
     *
     * A visit whose fingerprint changed (ADR 050, E5): when exactly one visit of a case key left the file and exactly
     * one new row with that case key is no known visit, the new row takes over the old encounter (VisitReplacement).
     */
    #[\Override]
    public function reprocess(SchemaWriteContext $context, array $rows): SchemaWriteResult
    {
        $connection = $this->entityManager->getConnection();
        /** @var list<array{visit_fingerprint: string, encounter_id: int|string, case_key: string}> $existingRows */
        $existingRows = $connection->fetchAllAssociative(
            'SELECT v.visit_fingerprint, v.encounter_id, e.case_key FROM ed_visit v JOIN encounter e ON e.id = v.encounter_id WHERE v.import_id = ?',
            [$context->importId],
        );
        $existing = [];
        foreach ($existingRows as $row) {
            $existing[$row['visit_fingerprint']] = (int) $row['encounter_id'];
        }
        $connection->executeStatement('DELETE FROM encounter_suspected_duplicate WHERE import_id = ?', [$context->importId]);

        $inFile = [];
        foreach ($rows as $row) {
            if ($row instanceof EdVisitRow) {
                $inFile[$row->visitFingerprint] = $row->caseKey;
            }
        }

        $removed = [];
        foreach ($existingRows as $row) {
            if (!isset($inFile[$row['visit_fingerprint']])) {
                $removed[$row['visit_fingerprint']] = ['encounterId' => (int) $row['encounter_id'], 'caseKey' => $row['case_key']];
            }
        }
        $pairing = VisitReplacement::pair($removed, $this->arrivedRows($context, array_diff_key($inFile, $existing)));
        $this->replacement->apply($context->importId, $context->hospitalId, $pairing['replacements'], $pairing['ambiguous']);

        // The replaced visits keep their encounter: they leave the removal and get the new fingerprint.
        $replacedEncounters = array_flip($pairing['replacements']);
        $this->deleteVisits(array_values(array_filter(
            array_map(static fn (array $visit): int => $visit['encounterId'], $removed),
            static fn (int $encounterId): bool => !isset($replacedEncounters[$encounterId]),
        )));
        foreach ($pairing['replacements'] as $fingerprint => $encounterId) {
            $connection->executeStatement('UPDATE ed_visit SET visit_fingerprint = ? WHERE encounter_id = ?', [(string) $fingerprint, $encounterId]);
        }

        return $this->writeRows($context, $rows, [...array_intersect_key($existing, $inFile), ...$pairing['replacements']]);
    }

    /**
     * The new rows that are no visit of another import (those are duplicates and stay skipped), with their case key.
     *
     * @param array<string, string> $new case key by fingerprint of the rows that are no visit of this import
     *
     * @return array<string, string>
     */
    private function arrivedRows(SchemaWriteContext $context, array $new): array
    {
        if ([] === $new) {
            return [];
        }

        $known = $this->entityManager->getConnection()->fetchFirstColumn(
            'SELECT visit_fingerprint FROM ed_visit WHERE hospital_id = ? AND key_generation = ? AND visit_fingerprint = ANY(CAST(? AS TEXT[]))',
            [$context->hospitalId, $context->keyGeneration, '{'.implode(',', array_map(static fn (string $fingerprint): string => '"'.$fingerprint.'"', array_keys($new))).'}'],
        );

        return array_diff_key($new, array_flip(array_map(strval(...), $known)));
    }

    /**
     * @param list<EncounterRecordRow> $rows
     * @param array<string, int>       $kept encounter id of the import's visits that stay, by fingerprint
     */
    private function writeRows(SchemaWriteContext $context, array $rows, array $kept): SchemaWriteResult
    {
        /** @var Hospital $hospitalReference */
        $hospitalReference = $this->entityManager->getReference(Hospital::class, $context->hospitalId);
        /** @var Import $importReference */
        $importReference = $this->entityManager->getReference(Import::class, $context->importId);

        $inserted = 0;
        $suspected = 0;
        $days = [];
        $diagrams = [];
        $indicators = [];
        // Visits of this import not reached yet in the file: a visit is compared only with earlier ones, as when
        // the file was first imported.
        $notYetReached = array_flip($kept);
        foreach ($rows as $row) {
            if (!$row instanceof EdVisitRow) {
                throw new \LogicException(sprintf('The ed_visit handler got a row of %s.', $row::class));
            }

            $visit = $row->toEdVisit($hospitalReference, $importReference, $context->keyGeneration);
            if (isset($kept[$row->visitFingerprint])) {
                $encounterId = $kept[$row->visitFingerprint];
                $this->encounters->updateKnown($visit, $encounterId);
            } else {
                $encounterId = $this->encounters->insertIfNewReturningId($visit);
                if (null === $encounterId) {
                    continue;
                }
            }
            unset($notYetReached[$encounterId]);

            ++$inserted;
            foreach ([$row->triage->getDiagram(), $row->retriage->getDiagram()] as $code) {
                if (null !== $code) {
                    $diagrams[$code] = true;
                }
            }
            foreach ([$row->triage->getIndicator(), $row->retriage->getIndicator()] as $code) {
                if (null !== $code) {
                    $indicators[$code] = true;
                }
            }
            $days[$visit->getAnchorAt()->format('Y-m-d')] = true;
            if ($this->recordSuspectedDuplicates($context->importId, $encounterId, $row->line, $visit->getAnchorSource()->value, $notYetReached)) {
                ++$suspected;
            }
        }

        $seenAt = $this->clock->now();
        $this->firstSeen->record(MtsCatalogKind::Diagram, array_fill_keys(array_map(strval(...), array_keys($diagrams)), $seenAt), ['import_id' => $context->importId]);
        $this->firstSeen->record(MtsCatalogKind::Indicator, array_fill_keys(array_map(strval(...), array_keys($indicators)), $seenAt), ['import_id' => $context->importId]);

        $days = array_map(strval(...), array_keys($days));
        sort($days);

        return new SchemaWriteResult($inserted, $days, suspectedDuplicates: $suspected);
    }

    /**
     * Removes the import's ED visits (import deletion; ADR 029) with what belongs to them, see deleteVisits().
     */
    #[\Override]
    public function removeForImport(int $importId): int
    {
        $connection = $this->entityManager->getConnection();
        $connection->executeStatement('DELETE FROM encounter_suspected_duplicate WHERE import_id = ?', [$importId]);
        $visits = array_map(intval(...), $connection->fetchFirstColumn('SELECT encounter_id FROM ed_visit WHERE import_id = ?', [$importId]));
        $this->deleteVisits($visits);

        return \count($visits);
    }

    /**
     * Removes ED visits with their ED matching history, the suspected duplicates and validation items that
     * name them (their encounter stays, so the foreign keys no longer cascade). The encounters keep their
     * effective IVENA assignment and the records of other imports (#1300); when the import is deleted,
     * EncounterImportDataRemover then removes the encounters left without records (#1644).
     *
     * @param list<int> $encounterIds
     */
    private function deleteVisits(array $encounterIds): void
    {
        if ([] === $encounterIds) {
            return;
        }

        $connection = $this->entityManager->getConnection();
        $ids = ['{'.implode(',', $encounterIds).'}'];
        $connection->executeStatement('DELETE FROM encounter_match WHERE encounter_id = ANY(CAST(? AS INT[]))', $ids);
        $connection->executeStatement('DELETE FROM encounter_suspected_duplicate WHERE encounter_id = ANY(CAST(? AS INT[])) OR existing_encounter_id = ANY(CAST(? AS INT[]))', [...$ids, ...$ids]);
        $connection->executeStatement('DELETE FROM encounter_validation_item WHERE encounter_id = ANY(CAST(? AS INT[]))', $ids);
        $connection->executeStatement('UPDATE encounter_validation_item SET replacement_encounter_id = NULL WHERE replacement_encounter_id = ANY(CAST(? AS INT[]))', $ids);
        $connection->executeStatement('DELETE FROM ed_visit WHERE encounter_id = ANY(CAST(? AS INT[]))', $ids);
    }

    /**
     * An ED visit is an encounter of its own and never waits for one (no pending records).
     */
    #[\Override]
    public function attach(string $recordId, int $encounterId): bool
    {
        return false;
    }

    /**
     * @return bool whether the new visit is a suspected duplicate of at least one earlier visit
     */
    /**
     * @param array<int, string> $notYetReached fingerprint by encounter id of the visits of this import later in the file, which are not compared
     */
    private function recordSuspectedDuplicates(int $importId, int $encounterId, int $line, string $anchorSource, array $notYetReached): bool
    {
        $matches = array_values(array_filter(
            $this->encounters->findSuspectedDuplicatesOf($encounterId, self::SUSPECTED_DUPLICATE_WINDOW_MINUTES),
            static fn (array $match): bool => !isset($notYetReached[$match['id']]),
        ));
        foreach ($matches as $match) {
            $this->entityManager->getConnection()->executeStatement(
                'INSERT INTO encounter_suspected_duplicate (import_id, encounter_id, existing_encounter_id, line_number, anchor_difference_minutes, anchor_source, existing_anchor_source) VALUES (?, ?, ?, ?, ?, ?, ?)',
                [$importId, $encounterId, $match['id'], $line, $match['difference_minutes'], $anchorSource, $match['anchor_source']],
                [Types::INTEGER, Types::INTEGER, Types::INTEGER, Types::INTEGER, Types::SMALLINT, Types::STRING, Types::STRING],
            );
        }

        return [] !== $matches;
    }
}
