<?php

declare(strict_types=1);

namespace App\Import\Application\Event;

final class ImportCompleted
{
    /**
     * @param string|null $runId Set by every import run since #2837; nullable for plugin API compatibility
     */
    public function __construct(
        public int $importId,
        public ?string $runId = null,
    ) {
    }
}
