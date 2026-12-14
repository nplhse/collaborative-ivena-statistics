<?php

declare(strict_types=1);

namespace App\Statistics\CaseFlow\Application\GeographicSegment;

final readonly class GeographicSegmentDistributionRow
{
    /**
     * @param ?int    $count                null when the segment cell is hidden (#2516)
     * @param ?float  $segmentPercent       null when the segment cell is hidden
     * @param ?string $hiddenLabel          text shown instead of a hidden segment cell ("< 10", "< 3 hospitals", …)
     * @param ?string $referenceHiddenLabel text shown instead of a hidden reference cell
     */
    public function __construct(
        public string $labelTranslationKey,
        public ?int $count,
        public ?float $segmentPercent,
        public ?float $referencePercent = null,
        public ?float $deltaPp = null,
        public string $barClass = '',
        public ?string $hiddenLabel = null,
        public ?string $referenceHiddenLabel = null,
    ) {
    }

    /**
     * A hidden cell keeps neither its count nor its share; the delta is left out when either side is hidden, because
     * it would give the hidden share away.
     */
    public static function fromCategory(
        string $labelTranslationKey,
        GeographicSegmentCategoryCount $counts,
        int $segmentTotal,
        int $referenceTotal,
        bool $compareToReference,
        string $barClass = '',
        ?string $hiddenLabel = null,
        ?string $referenceHiddenLabel = null,
    ): self {
        $rawSegmentPercent = null === $hiddenLabel
            ? GeographicSegmentShareMath::percent($counts->segmentCount, $segmentTotal)
            : null;
        $rawReferencePercent = $compareToReference && null === $referenceHiddenLabel
            ? GeographicSegmentShareMath::percent($counts->referenceCount, $referenceTotal)
            : null;
        $rawDeltaPp = $compareToReference && null !== $rawSegmentPercent
            ? GeographicSegmentShareMath::deltaPp($rawSegmentPercent, $rawReferencePercent)
            : null;

        return new self(
            $labelTranslationKey,
            null === $hiddenLabel ? $counts->segmentCount : null,
            null === $hiddenLabel ? GeographicSegmentShareMath::roundDisplay($rawSegmentPercent) ?? 0.0 : null,
            GeographicSegmentShareMath::roundDisplay($rawReferencePercent),
            GeographicSegmentShareMath::roundDisplay($rawDeltaPp),
            $barClass,
            $hiddenLabel,
            $compareToReference ? $referenceHiddenLabel : null,
        );
    }
}
