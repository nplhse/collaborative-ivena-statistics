<?php

declare(strict_types=1);

namespace App\Encounter\Infrastructure\HospitalDataRemoval;

use App\Encounter\Application\Import\EncounterSchemaHandlerRegistry;
use App\Encounter\Contract\Plugin\EncounterHospitalDataRemoverInterface;
use App\Encounter\Domain\Entity\EncounterAccessGrant;
use App\Encounter\Domain\Entity\EncounterImport;
use App\Encounter\Domain\Entity\EncounterKeyState;
use App\Encounter\Infrastructure\Repository\EncounterImportRepository;
use App\Import\Application\HospitalDataRemoval\HospitalImportDeleter;
use App\Shared\Application\HospitalDataRemoval\HospitalDataRemovalParticipantInterface;
use App\Shared\Infrastructure\Audit\AuditPersonalValueEraser;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * Removes the hospital's encounter data (#1539, ADR 052 section 9), which an import deletion alone leaves behind:
 *
 * 1. every encounter import, those of attaching schemas before those of creating schemas, as the key change does
 *    (each with its data removers, visits, links, decisions, rejects and source file);
 * 2. what each plugin keeps about the hospital beyond its imports (EncounterHospitalDataRemoverInterface);
 * 3. the remaining encounters, pending assignments, decisions, the key state and the encounter grants.
 *
 * The audit entries of the deleted encounter imports, key state, grants and plugin rows lose their `changes` (ADR 052,
 * section 9). Those of the encounter imports (of every import type) and the plugin rows are cleared first, because
 * deleting the imports already takes them (ON DELETE CASCADE); the plugins clear theirs through
 * EncounterHospitalDataRemoverInterface::clearAuditChangesForHospital().
 */
#[AsTaggedItem(priority: 200)]
final readonly class EncounterHospitalDataRemovalParticipant implements HospitalDataRemovalParticipantInterface
{
    /** Core tables keyed by hospital, in the order they are deleted. */
    private const array TABLES = [
        'pending_assignments' => 'encounter_pending_assignment',
        'assignment_decisions' => 'encounter_assignment_decision',
        'encounters' => 'encounter',
        'key_states' => 'encounter_key_state',
        'encounter_grants' => 'encounter_access_grant',
    ];

    public function __construct(
        private Connection $connection,
        private EncounterImportRepository $encounterImports,
        private EncounterSchemaHandlerRegistry $handlers,
        private HospitalImportDeleter $importDeleter,
        private AuditPersonalValueEraser $auditEraser,
        private EncounterHospitalDataRemovers $pluginRemovers,
    ) {
    }

    #[\Override]
    public function key(): string
    {
        return 'encounters';
    }

    #[\Override]
    public function label(): TranslatableInterface
    {
        return new TranslatableMessage('hospital_data_removal.step.encounters', [], 'allocation');
    }

    #[\Override]
    public function countForHospital(int $hospitalId): array
    {
        $counts = ['encounter_imports' => \count($this->encounterImports->importsOfHospital($hospitalId))];
        foreach ($this->pluginRemovers->all() as $remover) {
            foreach ($remover->countForHospital($hospitalId) as $item => $count) {
                $counts[$remover->key().'_'.$item] = $count;
            }
        }
        foreach (self::TABLES as $item => $table) {
            $counts[$item] = (int) $this->connection->fetchOne(\sprintf('SELECT COUNT(*) FROM %s WHERE hospital_id = :hospital', $table), ['hospital' => $hospitalId]);
        }

        return $counts;
    }

    #[\Override]
    public function removeForHospital(int $hospitalId): array
    {
        $this->auditEraser->clearChangesOfEntitiesSelectedBy(
            EncounterImport::class,
            'SELECT ei.id FROM encounter_import ei JOIN import i ON i.id = ei.import_id WHERE i.hospital_id = :hospital',
            ['hospital' => $hospitalId],
        );
        foreach ($this->pluginRemovers->all() as $remover) {
            $remover->clearAuditChangesForHospital($hospitalId);
        }

        $removed = ['encounter_imports' => $this->importDeleter->delete($hospitalId, $this->deletionOrder($hospitalId))];

        foreach ($this->pluginRemovers->all() as $remover) {
            foreach ($remover->removeForHospital($hospitalId) as $item => $count) {
                $removed[$remover->key().'_'.$item] = $count;
            }
        }

        /** @var list<int|string> $grantIds */
        $grantIds = $this->connection->fetchFirstColumn('SELECT id FROM encounter_access_grant WHERE hospital_id = :hospital', ['hospital' => $hospitalId]);
        $this->auditEraser->clearChangesOfEntitiesSelectedBy(EncounterKeyState::class, 'SELECT id FROM encounter_key_state WHERE hospital_id = :hospital', ['hospital' => $hospitalId]);
        foreach (self::TABLES as $item => $table) {
            $removed[$item] = (int) $this->connection->executeStatement(\sprintf('DELETE FROM %s WHERE hospital_id = :hospital', $table), ['hospital' => $hospitalId]);
        }
        $this->auditEraser->clearChangesOfEntities(EncounterAccessGrant::class, $grantIds);

        return $removed;
    }

    /**
     * Imports of attaching schemas first, then those of creating schemas, each ascending by id (as the key change).
     *
     * @return list<int>
     */
    private function deletionOrder(int $hospitalId): array
    {
        $attaching = [];
        $creating = [];
        foreach ($this->encounterImports->importsOfHospital($hospitalId) as $importId => $schema) {
            if (true === $this->handlers->find($schema)?->createsEncounters()) {
                $creating[] = $importId;
            } else {
                $attaching[] = $importId;
            }
        }

        return [...$attaching, ...$creating];
    }
}
