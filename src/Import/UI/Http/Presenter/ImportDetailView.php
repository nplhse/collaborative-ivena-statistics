<?php

declare(strict_types=1);

namespace App\Import\UI\Http\Presenter;

use App\Import\Application\DTO\ImportDetailSection;
use App\Import\Application\DTO\ImportTypeDetailSection;
use App\Import\UI\Http\Presenter\Coverage\ImportCoverageView;

/** @psalm-suppress PossiblyUnusedProperty Consumed by the import detail template. */
final readonly class ImportDetailView
{
    /**
     * @param list<ImportDetailAction>  $recordActions
     * @param list<ImportDetailSection> $sections
     */
    public function __construct(
        public string $typeLabel,
        public string $importedRecordsLabel,
        public bool $showsDeduplication,
        public string $deleteConfirmation,
        public string $reprocessConfirmation,
        public array $recordActions,
        public ImportCoverageView $coverage,
        public ?ImportTypeDetailSection $typeSection = null,
        /**
         * Whether duplicates were discarded or replaced an earlier row; only allocation imports decide that per row.
         * Encounter imports skip known visits, so they show only the number of duplicates (#1418).
         */
        public bool $showsDeduplicationBreakdown = false,
        /** Sections of other contexts (`import.detail_section`), for imports of any type. */
        public array $sections = [],
    ) {
    }
}
