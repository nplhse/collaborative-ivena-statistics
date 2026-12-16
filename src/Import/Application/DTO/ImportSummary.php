<?php

declare(strict_types=1);

namespace App\Import\Application\DTO;

use App\Import\Domain\ValueObject\ImportShortNameReport;

final readonly class ImportSummary
{
    public function __construct(
        public int $total,
        public int $ok,
        public int $rejected,
        /** @var array<string, int> reject category (RowRejectException::reasonCategory()) => rows */
        public array $rejectReasons = [],
        /** Rows of other hospitals (not imported, not in total) and unknown short names (#2647); null outside allocations. */
        public ?ImportShortNameReport $shortNameReport = null,
    ) {
    }

    public static function empty(): self
    {
        return new self(0, 0, 0);
    }

    public function rejectionRatio(): float
    {
        if (0 === $this->total) {
            return 0.0;
        }

        return $this->rejected / $this->total;
    }

    public function isEmpty(): bool
    {
        return 0 === $this->total;
    }
}
