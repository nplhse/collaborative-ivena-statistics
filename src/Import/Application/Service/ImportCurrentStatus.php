<?php

declare(strict_types=1);

namespace App\Import\Application\Service;

use App\Import\Application\Contracts\ImportRunLookupInterface;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportStatus;
use Symfony\Component\Uid\Uuid;

/**
 * Status of the current run of an import. The import itself keeps the result of the previous run until the worker
 * starts the new one (#3451).
 */
final readonly class ImportCurrentStatus
{
    public function __construct(
        private ImportRunLookupInterface $runs,
    ) {
    }

    public function of(Import $import): ImportStatus
    {
        $status = $import->getStatus() ?? ImportStatus::PENDING;
        $runId = $import->getCurrentRunId();
        if (!$status->isFinal() || !$runId instanceof Uuid) {
            return $status;
        }

        return false === $this->runs->findById($runId)?->isFinished() ? ImportStatus::PENDING : $status;
    }
}
