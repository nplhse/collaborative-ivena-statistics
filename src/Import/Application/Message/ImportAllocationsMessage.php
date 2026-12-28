<?php

declare(strict_types=1);

namespace App\Import\Application\Message;

use App\Import\Domain\Enum\ImportType;
use Symfony\Component\Messenger\Attribute\AsMessage;

#[AsMessage('async_priority_high')]
final readonly class ImportAllocationsMessage implements ImportRunMessageInterface
{
    public function __construct(
        public int $importId,
        public string $runId,
        public ?int $initiatedByUserId = null,
        public ?int $batchRunId = null,
    ) {
    }

    #[\Override]
    public function getImportId(): int
    {
        return $this->importId;
    }

    #[\Override]
    public function getRunId(): string
    {
        return $this->runId;
    }

    #[\Override]
    public function getImportType(): ImportType
    {
        return ImportType::ALLOCATION;
    }
}
