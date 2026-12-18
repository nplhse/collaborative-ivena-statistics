<?php

declare(strict_types=1);

namespace App\Import\Application\Event;

final class ImportCompleted
{
    /**
     * @param string|null $runId Null for runs started by legacy messages
     */
    public function __construct(
        public int $importId,
        public ?string $runId = null,
    ) {
    }
}
