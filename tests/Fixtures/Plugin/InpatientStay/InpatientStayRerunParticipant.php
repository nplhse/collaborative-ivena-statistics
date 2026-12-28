<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Plugin\InpatientStay;

use App\Import\Application\Contracts\ImportRerunParticipantInterface;

final readonly class InpatientStayRerunParticipant implements ImportRerunParticipantInterface
{
    #[\Override]
    public function beforeRerun(int $importId): void
    {
        InpatientStayHookCalls::record('rerun:'.$importId);
    }

    #[\Override]
    public function beforeDuplicatesRemoved(int $importId, array $allocationIds): void
    {
        InpatientStayHookCalls::record('duplicates:'.$importId);
    }
}
