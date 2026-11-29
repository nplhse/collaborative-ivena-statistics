<?php

declare(strict_types=1);

namespace App\Tests\Research\Unit\Domain\Enum;

use App\Research\Domain\Enum\DataRequestStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Which states are final or editable, and how they are shown (ADR 045).
 */
final class DataRequestStatusTest extends TestCase
{
    /**
     * @return iterable<string, array{DataRequestStatus, string, string}>
     */
    public static function labelsAndBadges(): iterable
    {
        yield 'draft' => [DataRequestStatus::Draft, 'data_request.status.draft', 'secondary'];
        yield 'submitted' => [DataRequestStatus::Submitted, 'data_request.status.submitted', 'azure'];
        yield 'returned' => [DataRequestStatus::Returned, 'data_request.status.returned', 'azure'];
        yield 'in review' => [DataRequestStatus::InReview, 'data_request.status.in_review', 'blue'];
        yield 'revision requested' => [DataRequestStatus::RevisionRequested, 'data_request.status.revision_requested', 'yellow'];
        yield 'stalled' => [DataRequestStatus::Stalled, 'data_request.status.stalled', 'yellow'];
        yield 'approved' => [DataRequestStatus::Approved, 'data_request.status.approved', 'green'];
        yield 'rejected' => [DataRequestStatus::Rejected, 'data_request.status.rejected', 'red'];
        yield 'expired' => [DataRequestStatus::Expired, 'data_request.status.expired', 'secondary'];
        yield 'withdrawn' => [DataRequestStatus::Withdrawn, 'data_request.status.withdrawn', 'secondary'];
    }

    public function testOnlyRejectedExpiredAndWithdrawnAreFinal(): void
    {
        $final = array_values(array_filter(DataRequestStatus::cases(), static fn (DataRequestStatus $status): bool => $status->isFinal()));

        self::assertSame([DataRequestStatus::Rejected, DataRequestStatus::Expired, DataRequestStatus::Withdrawn], $final);
    }

    public function testTheApplicantMayEditDraftsAndRequestsHandedBack(): void
    {
        $editable = array_values(array_filter(DataRequestStatus::cases(), static fn (DataRequestStatus $status): bool => $status->isEditable()));

        self::assertSame([DataRequestStatus::Draft, DataRequestStatus::Returned, DataRequestStatus::RevisionRequested], $editable);
    }

    public function testARequestIsUnderReviewFromSubmissionToTheDecision(): void
    {
        $underReview = array_values(array_filter(DataRequestStatus::cases(), static fn (DataRequestStatus $status): bool => $status->isUnderReview()));

        self::assertSame([DataRequestStatus::Submitted, DataRequestStatus::Returned, DataRequestStatus::InReview, DataRequestStatus::RevisionRequested, DataRequestStatus::Stalled], $underReview);
    }

    #[DataProvider('labelsAndBadges')]
    public function testEveryStatusHasALabelAndABadgeColour(DataRequestStatus $status, string $labelKey, string $badgeVariant): void
    {
        $label = $status->labelKey();
        $badge = $status->badgeVariant();

        self::assertSame($labelKey, $label);
        self::assertSame($badgeVariant, $badge);
    }
}
