<?php

declare(strict_types=1);

namespace App\Import\Application\Structure;

use App\Import\Application\DTO\ImportRunContext;
use App\Import\Application\Service\ImportRunLifecycle;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Entity\ImportReject;
use App\Import\Domain\Enum\ImportRunReasonCode;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use App\Import\Domain\ValueObject\ImportFileFormatProfile;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;

/**
 * Ends a run before any row is mapped when its source file has a layout the importer does not understand (#1005).
 * Like a missing file, this happens before the rows of an earlier run are removed. The facts go into one reject, so
 * they show in the reject list of the import.
 *
 * Either way the format profile of the file (#1993) is put on the import: on the loaded import when the file passes
 * (the handler writes it with the start of the run), with the failure otherwise.
 *
 * Legacy messages without a run (#2337) go through failUnsupportedWithoutRun(): the same check and the same changes
 * to the import, without the run lifecycle.
 */
final readonly class ImportFileStructureGuard
{
    /** @psalm-suppress PossiblyUnusedMethod Wired by Symfony DI. */
    public function __construct(
        private ImportFileStructureCheck $check,
        private ImportRunLifecycle $runLifecycle,
        private ManagerRegistry $managerRegistry,
        #[Target('import')]
        private LoggerInterface $importLogger,
    ) {
    }

    /**
     * @param Import $import the import of the run, as the handler loaded it
     *
     * @return bool|null null when the file passes; otherwise whether the run was ended as failed (false: superseded)
     */
    public function failUnsupported(ImportRunContext $context, string $source, ImportType $type, Import $import): ?bool
    {
        $result = $this->check->inspect($source, $type);
        $profile = $result->profile;
        $problem = $result->problem;
        if (!$problem instanceof ImportFileStructureProblem) {
            if ($profile instanceof ImportFileFormatProfile) {
                $import->applyFormatProfile($profile);
            }

            return null;
        }

        $this->importLogger->warning('import.format_unsupported', [
            'id' => $context->importId,
            'run_id' => $context->runId->toRfc4122(),
            'missing_headers' => $problem->missingHeaders,
            'records' => $problem->records,
            'header_columns' => $problem->headerColumns,
            'mismatched_records' => $problem->mismatchedRecords,
            'first_mismatched_record' => $problem->firstMismatchedRecord,
        ]);

        return $this->runLifecycle->fail(
            $context,
            ImportRunReasonCode::FormatUnsupported,
            fn (Import $import) => $this->markUnsupported($import, $problem, $profile),
        );
    }

    /**
     * The check for a legacy message without a run (#2337). On a problem the import is failed like in a run (status,
     * run count, profile, one reject); the caller flushes and reports the outcome.
     *
     * @return bool whether the file has an unsupported layout
     */
    public function failUnsupportedWithoutRun(string $source, ImportType $type, Import $import): bool
    {
        $result = $this->check->inspect($source, $type);
        $profile = $result->profile;
        $problem = $result->problem;
        if (!$problem instanceof ImportFileStructureProblem) {
            if ($profile instanceof ImportFileFormatProfile) {
                $import->applyFormatProfile($profile);
            }

            return false;
        }

        $this->importLogger->warning('import.format_unsupported', [
            'id' => $import->getId(),
            'legacy_message' => true,
            'missing_headers' => $problem->missingHeaders,
            'records' => $problem->records,
            'header_columns' => $problem->headerColumns,
            'mismatched_records' => $problem->mismatchedRecords,
            'first_mismatched_record' => $problem->firstMismatchedRecord,
        ]);
        $this->markUnsupported($import, $problem, $profile);

        return true;
    }

    private function markUnsupported(Import $import, ImportFileStructureProblem $problem, ?ImportFileFormatProfile $profile): void
    {
        $import->applyFormatProfile($profile);
        $import->setStatus(ImportStatus::FAILED);
        $import->incrementRunCount();

        $reject = new ImportReject();
        $reject->setImport($import);
        $reject->setLineNumber($problem->firstMismatchedRecord);
        $reject->setMessages([$problem->message()]);
        $reject->setRow([]);
        $this->managerRegistry->getManager()->persist($reject);
    }
}
