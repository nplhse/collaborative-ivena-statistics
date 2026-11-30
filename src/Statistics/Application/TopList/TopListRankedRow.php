<?php

declare(strict_types=1);

namespace App\Statistics\Application\TopList;

use App\Statistics\Application\CellSuppression\CellSuppressionReason;

final readonly class TopListRankedRow
{
    /**
     * @param list<int> $hospitalIds hospitals behind the count, for the small-cell rule (#1858)
     */
    public function __construct(
        public string $identity,
        public string $label,
        public int $count,
        public float $share,
        public int $rank,
        public ?int $entityId = null,
        public ?string $publicId = null,
        public array $hospitalIds = [],
        public ?CellSuppressionReason $suppression = null,
    ) {
    }

    /**
     * The row without its figures: count and share become 0, so a view that ignores the reason cannot leak them.
     */
    public function suppressed(CellSuppressionReason $reason): self
    {
        return new self(
            $this->identity,
            $this->label,
            0,
            0.0,
            $this->rank,
            $this->entityId,
            $this->publicId,
            [],
            $reason,
        );
    }
}
