<?php

declare(strict_types=1);

namespace App\Import\Application\Service;

use App\Allocation\Application\Service\HospitalPermissionAccess;
use App\Allocation\Domain\Enum\HospitalPermission;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Entity\ImportRun;
use App\Import\Domain\Enum\ImportRunReasonCode;
use App\Import\Domain\Enum\ImportRunTrigger;
use App\User\Domain\Entity\User;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Uid\Uuid;

/**
 * Whether an import may be processed (#2545). The creator always stays the uploader; whose import permission counts
 * depends on who started the run:
 *
 * - an upload: the uploader;
 * - a reprocess from the detail page or the import list: the user who starts it;
 * - a console run (`app:import:start`, `app:import:requeue-all`): nobody, an operator runs it.
 *
 * The message handlers, the reprocess action and the bulk reprocess decide the same way.
 */
final readonly class ImportRunPermissionCheck
{
    public function __construct(
        private HospitalPermissionAccess $hospitalPermissionAccess,
        private ManagerRegistry $managerRegistry,
    ) {
    }

    /**
     * For a message handler: the run's trigger and initiator decide. A message queued before import runs existed has
     * no run and is checked like an upload.
     *
     * @return ImportRunReasonCode|null why the run may not process the import, or null if it may
     */
    public function failureForRun(Import $import, ?Uuid $runId): ?ImportRunReasonCode
    {
        $run = $runId instanceof Uuid ? $this->managerRegistry->getManagerForClass(ImportRun::class)?->find(ImportRun::class, $runId) : null;
        $trigger = $run instanceof ImportRun ? $run->getTrigger() : ImportRunTrigger::Upload;

        return match ($trigger) {
            ImportRunTrigger::Upload => $this->failureFor($import, $import->getCreatedBy()),
            ImportRunTrigger::Reprocess, ImportRunTrigger::BulkReprocess => $this->failureFor($import, $run?->getInitiatedBy()),
            ImportRunTrigger::Console, ImportRunTrigger::BatchRequeue => $this->failureFor($import, null, checkPermission: false),
        };
    }

    /**
     * For a reprocess that $user starts from the detail page or the import list.
     *
     * @return ImportRunReasonCode|null why $user may not reprocess the import, or null if they may
     */
    public function failureForReprocess(Import $import, User $user): ?ImportRunReasonCode
    {
        return $this->failureFor($import, $user);
    }

    private function failureFor(Import $import, ?User $user, bool $checkPermission = true): ?ImportRunReasonCode
    {
        if (!$import->getCreatedBy() instanceof User) {
            return ImportRunReasonCode::MissingCreator;
        }

        $hospitalId = $import->getHospital()?->getId();
        if (null === $hospitalId) {
            return ImportRunReasonCode::MissingHospital;
        }

        if ($checkPermission
            && (!$user instanceof User || !$this->hospitalPermissionAccess->hasPermission($user, $hospitalId, HospitalPermission::Import))) {
            return ImportRunReasonCode::MissingImportPermission;
        }

        return null;
    }
}
