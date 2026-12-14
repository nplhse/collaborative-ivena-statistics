<?php

declare(strict_types=1);

namespace App\Import\Application\DTO;

final readonly class ImportRequeueBatchOptions
{
    public function __construct(
        public bool $dryRun = false,
        public int $fromId = 1,
        public ?int $limit = null,
        public ?int $onlyId = null,
        /** @var list<int>|null */
        public ?array $onlyIds = null,
        public bool $resume = false,
        public ?int $runId = null,
        public int $maxRetriesPerImport = 3,
        public ?int $initiatedByUserId = null,
    ) {
        // The orchestrator relies on at least one attempt per import (#2036); the console input checks the same.
        if ($maxRetriesPerImport < 1) {
            throw new \InvalidArgumentException(sprintf('maxRetriesPerImport must be at least 1, %d given.', $maxRetriesPerImport));
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'dryRun' => $this->dryRun,
            'fromId' => $this->fromId,
            'limit' => $this->limit,
            'onlyId' => $this->onlyId,
            'onlyIds' => $this->onlyIds,
            'resume' => $this->resume,
            'runId' => $this->runId,
            'maxRetriesPerImport' => $this->maxRetriesPerImport,
            'initiatedByUserId' => $this->initiatedByUserId,
        ];
    }
}
