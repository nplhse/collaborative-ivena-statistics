<?php

declare(strict_types=1);

namespace App\Statistics\Application\SummarizedReport\TransportTimeProfile\Dto;

use App\Statistics\Application\SummarizedReport\TransportTimeProfile\TransportTimeProfileMath;

final readonly class TransportTimeProfileCell
{
    public function __construct(
        public int $bucketN,
        public bool $smallSample,
        public ?int $count = null,
        public ?float $percent = null,
        public ?float $deltaPp = null,
        public string $heatClass = '',
        public ?int $rank = null,
        public ?int $rankDelta = null,
        public bool $enteredTop = false,
        public ?string $entityLabel = null,
        public ?string $linkUrl = null,
        public ?int $entityId = null,
        /** Text shown instead of count and share when the cell is hidden (#1858). */
        public ?string $suppressionLabel = null,
    ) {
    }

    /**
     * The cell without its figures: count and share become null, the bucket size is not shown either.
     */
    public function suppressed(string $label): self
    {
        return new self(0, false, null, null, null, '', $this->rank, null, false, $this->entityLabel, $this->linkUrl, $this->entityId, $label);
    }

    /**
     * The cell without its comparison with the overall share: share minus deviation is the overall share (#3202).
     */
    public function withoutDeviation(): self
    {
        return new self($this->bucketN, $this->smallSample, $this->count, $this->percent, null, '', $this->rank, $this->rankDelta, $this->enteredTop, $this->entityLabel, $this->linkUrl, $this->entityId, $this->suppressionLabel);
    }

    public function isEmpty(): bool
    {
        return null === $this->count
            && null === $this->percent
            && null === $this->entityLabel;
    }

    public function deltaBadgeClass(): string
    {
        return TransportTimeProfileMath::deltaBadgeClass($this->heatClass);
    }

    public function rankBadgeClass(): string
    {
        return TransportTimeProfileMath::rankBadgeClass($this->rankDelta, $this->enteredTop);
    }

    public function rankShiftClass(): string
    {
        return TransportTimeProfileMath::rankShiftClass($this->rankDelta, $this->enteredTop);
    }
}
