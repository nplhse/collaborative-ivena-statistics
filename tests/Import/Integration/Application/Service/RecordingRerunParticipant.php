<?php

declare(strict_types=1);

namespace App\Tests\Import\Integration\Application\Service;

use App\Import\Application\Contracts\ImportRerunParticipantInterface;
use Doctrine\DBAL\Connection;

final class RecordingRerunParticipant implements ImportRerunParticipantInterface
{
    /** @var array<int, int> allocations of the import that still existed, by import id */
    public array $allocationsSeen = [];

    public bool $insideTransaction = false;

    public function __construct(
        private readonly Connection $connection,
        private readonly bool $fail = false,
    ) {
    }

    #[\Override]
    public function beforeRerun(int $importId): void
    {
        $this->allocationsSeen[$importId] = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM allocation WHERE import_id = ?', [$importId]);
        $this->insideTransaction = $this->connection->isTransactionActive();

        if ($this->fail) {
            throw new \RuntimeException('snapshot failed');
        }
    }

    /** @var list<array{import: int, allocations: list<int>, existing: int, insideTransaction: bool}> */
    public array $duplicateCalls = [];

    #[\Override]
    public function beforeDuplicatesRemoved(int $importId, array $allocationIds): void
    {
        $this->duplicateCalls[] = [
            'import' => $importId,
            'allocations' => $allocationIds,
            'existing' => (int) $this->connection->fetchOne('SELECT COUNT(*) FROM allocation WHERE id = ANY(CAST(? AS INT[]))', ['{'.implode(',', $allocationIds).'}']),
            'insideTransaction' => $this->connection->isTransactionActive(),
        ];
    }
}
