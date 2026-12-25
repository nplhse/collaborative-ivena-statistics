<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Application\Overview;

use App\Shared\Application\DataCoverage\CoverageState;

final readonly class EncounterCoverageMonth
{
    public function __construct(
        public \DateTimeImmutable $month,
        public CoverageState $state,
        public int $visits,
    ) {
    }
}
