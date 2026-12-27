<?php

declare(strict_types=1);

namespace App\Import\UI\Http\Presenter\ShortName;

/**
 * One short name the last run did not know, with its assignment today (#3404).
 */
final readonly class ImportUnknownShortNameView
{
    public function __construct(
        public string $name,
        public int $rows,
        public bool $assigned,
        /** Whether the name now belongs to the hospital of the import. */
        public bool $assignedToImportHospital,
    ) {
    }
}
