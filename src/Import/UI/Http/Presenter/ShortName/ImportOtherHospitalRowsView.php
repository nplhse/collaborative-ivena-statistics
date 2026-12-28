<?php

declare(strict_types=1);

namespace App\Import\UI\Http\Presenter\ShortName;

/**
 * One hospital whose rows were found in an allocation file and not imported (#2647).
 */
final readonly class ImportOtherHospitalRowsView
{
    public function __construct(
        public int $hospitalId,
        public string $hospitalName,
        public int $rows,
        /** An import of that hospital with the same file or with the same rows, when there is one and the viewer may open it (#3406). */
        public ?int $existingImportId,
        /** Whether the viewer may import the file for that hospital. */
        public bool $canCreate,
        /** @var array{string, string}|null first and last day of the rows, when the hospital already has as many records in these days (#3448) */
        public ?array $importedPeriod = null,
    ) {
    }
}
