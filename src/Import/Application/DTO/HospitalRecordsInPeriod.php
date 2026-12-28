<?php

declare(strict_types=1);

namespace App\Import\Application\DTO;

final readonly class HospitalRecordsInPeriod
{
    public function __construct(
        public int $records,
        /** The import that holds all of them, or null when there are none or several imports hold them. */
        public ?int $onlyImportId,
    ) {
    }
}
