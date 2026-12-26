<?php

declare(strict_types=1);

namespace App\Import\Application\Service;

use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportRunTrigger;
use App\Shared\Infrastructure\Audit\AuditContext;
use Doctrine\ORM\EntityManagerInterface;

/** Stores a new import with the audit action `import.created` and starts its first run. */
final readonly class ImportCreator
{
    public function __construct(
        private EntityManagerInterface $em,
        private AuditContext $auditContext,
        private ImportStartDispatcher $startDispatcher,
    ) {
    }

    /**
     * Changes the caller made to other entities are flushed together with the import.
     *
     * @param array<string, mixed> $auditMetadata
     *
     * @return int the id of the stored import
     */
    public function create(Import $import, array $auditMetadata = []): int
    {
        $this->em->persist($import);
        $this->auditContext->beginIntent('import.created', $auditMetadata);
        try {
            $this->em->flush();
        } finally {
            $this->auditContext->endIntent();
        }

        $importId = $import->getId() ?? throw new \LogicException('Persisted Import entity has no ID.');
        $this->startDispatcher->dispatch($importId, $import->getCreatedBy()?->getId(), ImportRunTrigger::Upload);

        return $importId;
    }
}
