<?php

declare(strict_types=1);

namespace App\Import\Application\Mapping;

/**
 * Hospital labels seen in one closure file.
 *
 * The selected hospital stays the assignment target. Rows whose IVENA short name belongs to another hospital are
 * skipped and reported (#2669, ADR 055), unless `checkRows` is false.
 *
 * With the development-only hospital override (#878) a file with a single hospital label is stored on the selected
 * hospital without that check; `overriddenFileLabel` holds the label when it belongs to another hospital. Files with
 * several hospital labels are still checked row by row.
 */
final readonly class ClosureHospitalProfile
{
    public function __construct(
        public int $selectedHospitalId,
        public string $selectedDisplayName,
        public ?string $differingFileLabel,
        public bool $checkRows = true,
        public bool $hospitalOverride = false,
        public ?string $overriddenFileLabel = null,
    ) {
    }
}
