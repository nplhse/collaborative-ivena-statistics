<?php

declare(strict_types=1);

namespace App\Import\Application\Contracts;

use App\Import\Application\DTO\ImportDurationForecast;
use App\Import\Domain\Entity\Import;

interface ImportDurationForecastReaderInterface
{
    /** Null when the import is finished. */
    public function forImport(Import $import): ?ImportDurationForecast;
}
