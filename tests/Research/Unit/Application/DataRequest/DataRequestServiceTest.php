<?php

declare(strict_types=1);

namespace App\Tests\Research\Unit\Application\DataRequest;

use App\Research\Application\DataRequest\DataRequestService;
use App\Research\Domain\Enum\DataRequestStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Which transition submits the current version (ADR 045). The submission itself is tested with the database.
 */
final class DataRequestServiceTest extends TestCase
{
    /**
     * @return iterable<string, array{DataRequestStatus, ?string}>
     */
    public static function statuses(): iterable
    {
        yield 'draft: the first submission' => [DataRequestStatus::Draft, 'submit'];
        yield 'returned after the formal check' => [DataRequestStatus::Returned, 'resubmit'];
        yield 'revision requested by the Board' => [DataRequestStatus::RevisionRequested, 'submit_revision'];
        yield 'submitted' => [DataRequestStatus::Submitted, null];
        yield 'in review' => [DataRequestStatus::InReview, null];
        yield 'stalled' => [DataRequestStatus::Stalled, null];
        yield 'approved' => [DataRequestStatus::Approved, null];
        yield 'rejected' => [DataRequestStatus::Rejected, null];
        yield 'expired' => [DataRequestStatus::Expired, null];
        yield 'withdrawn' => [DataRequestStatus::Withdrawn, null];
    }

    #[DataProvider('statuses')]
    public function testOnlyADraftOrARequestHandedBackIsSubmitted(DataRequestStatus $status, ?string $expected): void
    {
        $transition = DataRequestService::submitTransition($status);

        self::assertSame($expected, $transition);
    }
}
