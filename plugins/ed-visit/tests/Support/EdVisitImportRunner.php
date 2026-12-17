<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Tests\Support;

use App\Allocation\Domain\Entity\Hospital;
use App\Import\Domain\Enum\ImportRunTrigger;
use App\Tests\Support\Encounter\EdVisitFileBuilder;
use App\Tests\Support\Encounter\EncounterImportRunner;
use App\User\Domain\Entity\User;
use Cois\Plugin\EdVisit\Application\Dimension\EdVisitDimension;

/**
 * EncounterImportRunner for ED visit files (#2714): uploads default to the schema `ed_visit`, and the visit lookups read
 * `ed_visit` with the labels of EdVisitFileBuilder.
 */
trait EdVisitImportRunner
{
    use EncounterImportRunner {
        storeEncounterFile as private storeEncounterFileOfSchema;
    }

    private function uploadEncounterFile(Hospital $hospital, User $creator, string $content, string $name, int $keyGeneration = 1, string $schema = EdVisitDimension::SCHEMA): int
    {
        $importId = $this->storeEncounterFile($hospital, $creator, $content, $name, $keyGeneration, $schema);
        $this->runEncounterImport($importId, ImportRunTrigger::Upload, (int) $creator->getId());

        return $importId;
    }

    private function storeEncounterFile(Hospital $hospital, User $creator, string $content, string $name, int $keyGeneration = 1, string $schema = EdVisitDimension::SCHEMA): int
    {
        return $this->storeEncounterFileOfSchema($hospital, $creator, $content, $name, $keyGeneration, $schema);
    }

    /**
     * @return array<string, int> visit label => encounter id, for the labels of EdVisitFileBuilder
     */
    private function visitIdsOfImport(int $importId, string ...$labels): array
    {
        $ids = [];
        foreach ($labels as $label) {
            $id = $this->connection()->fetchOne(
                'SELECT encounter_id FROM ed_visit WHERE import_id = ? AND visit_fingerprint = ?',
                [$importId, EdVisitFileBuilder::fingerprint($label)],
            );
            if (false !== $id) {
                $ids[$label] = (int) $id;
            }
        }

        return $ids;
    }

    private function encounterCount(int $importId): int
    {
        return (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM ed_visit WHERE import_id = ?', [$importId]);
    }
}
