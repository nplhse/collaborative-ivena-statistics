<?php

declare(strict_types=1);

namespace App\Tests\Import\Integration\Application\MessageHandler;

use App\Allocation\Domain\Entity\Allocation;
use App\Allocation\Domain\Entity\Assessment;
use App\Import\Application\Message\ImportAllocationsMessage;
use App\Import\Application\Service\ImportRunLifecycle;
use App\Import\Domain\Enum\ImportRunTrigger;
use App\Import\Domain\Enum\ImportStatus;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * An import dispatched through the message bus writes no audit entry per row, only the audit of the import itself.
 */
final class ImportAllocationsMessageHandlerMessageBusTest extends ImportAllocationsMessageHandlerTestCase
{
    public function testDispatchViaMessageBusRunsImportWithSuppressedAllocationAudits(): void
    {
        ['id' => $id] = $this->arrangeSingleRowSuccessfulCsvImport();
        $allocationAuditsBefore = $this->countAuditEntriesForEntityClass(Allocation::class);

        self::getContainer()->get(MessageBusInterface::class)->dispatch($this->uploadMessage($id));

        self::assertSame(
            $allocationAuditsBefore,
            $this->countAuditEntriesForEntityClass(Allocation::class),
            'Import via MessageBus must suppress per-row Allocation audit entries (middleware + handler path)',
        );
        self::assertSame(1, $this->countImportAuditEntriesWithIntent($id, 'import.run.finished'));
        self::assertSame(ImportStatus::COMPLETED, $this->imports->find($id)?->getStatus());
    }

    public function testDispatchViaMessageBusRunsImportWithSuppressedAssessmentAudits(): void
    {
        ['id' => $id] = $this->arrangeSingleRowSuccessfulCsvImport(withAssessment: true);
        $assessmentAuditsBefore = $this->countAuditEntriesForEntityClass(Assessment::class);

        self::getContainer()->get(MessageBusInterface::class)->dispatch($this->uploadMessage($id));

        self::assertSame(
            $assessmentAuditsBefore,
            $this->countAuditEntriesForEntityClass(Assessment::class),
            'Import via MessageBus must suppress per-row Assessment audit entries (middleware + handler path)',
        );
        self::assertSame(1, $this->countAssessmentsForImport($id));
    }

    private function uploadMessage(int $importId): ImportAllocationsMessage
    {
        $run = self::getContainer()->get(ImportRunLifecycle::class)->register($importId, ImportRunTrigger::Upload);

        return new ImportAllocationsMessage($importId, $run->getId()->toRfc4122());
    }
}
