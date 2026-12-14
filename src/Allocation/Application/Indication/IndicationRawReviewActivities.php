<?php

declare(strict_types=1);

namespace App\Allocation\Application\Indication;

use App\Allocation\Domain\Entity\IndicationRaw;
use App\Allocation\Domain\Enum\IndicationRawReviewStatus;
use App\User\Domain\Entity\User;

/**
 * What other users did with a raw indication, for the review page: who proposed the match and who reviewed it.
 * The viewer's own steps are left out.
 */
final class IndicationRawReviewActivities
{
    /**
     * @return list<array{label: string, user: User, at: \DateTimeImmutable}>
     */
    public static function byOtherUsers(IndicationRaw $raw, ?User $currentUser): array
    {
        $currentUserId = $currentUser?->getId();
        $activities = [];

        $firstMatcher = $raw->getFirstMatchedBy();
        $firstMatchedAt = $raw->getFirstMatchedAt();
        $reviewer = $raw->getReviewedBy();
        $reviewedAt = $raw->getReviewedAt();

        $firstMatcherId = $firstMatcher?->getId();
        $reviewerId = $reviewer?->getId();
        $sameActor = null !== $firstMatcherId && $firstMatcherId === $reviewerId;

        if (
            $firstMatcher instanceof User
            && $firstMatcherId !== $currentUserId
            && $firstMatchedAt instanceof \DateTimeImmutable
            && (!$sameActor || IndicationRawReviewStatus::NeedsReview === $raw->getReviewStatus())
        ) {
            $activities[] = [
                'label' => 'label.indication.match_proposed_by',
                'user' => $firstMatcher,
                'at' => $firstMatchedAt,
            ];
        }

        if (
            $reviewer instanceof User
            && $reviewerId !== $currentUserId
            && $reviewedAt instanceof \DateTimeImmutable
            && (!$sameActor || IndicationRawReviewStatus::NeedsReview !== $raw->getReviewStatus())
        ) {
            $label = match ($raw->getReviewStatus()) {
                IndicationRawReviewStatus::Unreviewed => 'label.indication.review_rejected_by',
                IndicationRawReviewStatus::Matched => 'label.indication.review_approved_by',
                default => 'label.indication.reviewed_by',
            };

            $activities[] = [
                'label' => $label,
                'user' => $reviewer,
                'at' => $reviewedAt,
            ];
        }

        return $activities;
    }
}
