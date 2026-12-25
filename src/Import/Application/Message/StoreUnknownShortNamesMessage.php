<?php

declare(strict_types=1);

namespace App\Import\Application\Message;

/**
 * Sent after an allocation or closure run found IVENA short names that belong to no hospital (#2647, #3264): stores
 * the names of this run in the short name list.
 */
final readonly class StoreUnknownShortNamesMessage
{
    /**
     * @param array<string, int> $nameRows short name => rows in the import
     * @param bool               $firstRun whether this was the first run of the import, so that its rows count only once
     */
    public function __construct(
        public int $hospitalId,
        public array $nameRows,
        public bool $firstRun,
    ) {
    }
}
