<?php

declare(strict_types=1);

namespace App\Research\Application\DataRequest;

use App\Research\Domain\Entity\DataRequest;
use App\Research\Domain\Enum\DataRequestStatus;
use Symfony\Component\Workflow\Attribute\AsWorkflow;
use Symfony\Component\Workflow\Attribute\Transition;

/**
 * The `data_request` state machine of a data extract request (#1635, ADR 045). The places are the cases of
 * DataRequestStatus, and the marking mirrors DataRequest::$status. DataRequestService and DataRequestReviewService
 * apply the transitions and record the times; DataRequestVoter decides who may trigger them.
 *
 * A state machine transition has one input place, so a transition with several input places repeats the attribute.
 */
#[AsWorkflow(
    name: 'data_request',
    supports: DataRequest::class,
    initialMarking: DataRequestStatus::Draft,
    places: DataRequestStatus::class,
)]
final class DataRequestWorkflow
{
    #[Transition(from: DataRequestStatus::Draft, to: DataRequestStatus::Submitted)]
    public const string SUBMIT = 'submit';

    #[Transition(from: DataRequestStatus::Submitted, to: DataRequestStatus::InReview)]
    public const string OPEN_ROUND = 'open_round';

    #[Transition(from: DataRequestStatus::Submitted, to: DataRequestStatus::Returned)]
    public const string RETURN = 'return';

    #[Transition(from: DataRequestStatus::Returned, to: DataRequestStatus::Submitted)]
    public const string RESUBMIT = 'resubmit';

    #[Transition(from: DataRequestStatus::InReview, to: DataRequestStatus::Approved)]
    public const string APPROVE = 'approve';

    #[Transition(from: DataRequestStatus::InReview, to: DataRequestStatus::Rejected)]
    #[Transition(from: DataRequestStatus::Stalled, to: DataRequestStatus::Rejected)]
    public const string REJECT = 'reject';

    #[Transition(from: DataRequestStatus::InReview, to: DataRequestStatus::RevisionRequested)]
    #[Transition(from: DataRequestStatus::Stalled, to: DataRequestStatus::RevisionRequested)]
    public const string REQUEST_REVISION = 'request_revision';

    #[Transition(from: DataRequestStatus::InReview, to: DataRequestStatus::Stalled)]
    public const string VETO = 'veto';

    #[Transition(from: DataRequestStatus::Stalled, to: DataRequestStatus::InReview)]
    public const string RESTART_ROUND = 'restart_round';

    #[Transition(from: DataRequestStatus::RevisionRequested, to: DataRequestStatus::InReview)]
    public const string SUBMIT_REVISION = 'submit_revision';

    #[Transition(from: DataRequestStatus::RevisionRequested, to: DataRequestStatus::Expired)]
    public const string EXPIRE = 'expire';

    #[Transition(from: DataRequestStatus::Draft, to: DataRequestStatus::Withdrawn)]
    #[Transition(from: DataRequestStatus::Submitted, to: DataRequestStatus::Withdrawn)]
    #[Transition(from: DataRequestStatus::Returned, to: DataRequestStatus::Withdrawn)]
    #[Transition(from: DataRequestStatus::InReview, to: DataRequestStatus::Withdrawn)]
    #[Transition(from: DataRequestStatus::RevisionRequested, to: DataRequestStatus::Withdrawn)]
    #[Transition(from: DataRequestStatus::Stalled, to: DataRequestStatus::Withdrawn)]
    #[Transition(from: DataRequestStatus::Approved, to: DataRequestStatus::Withdrawn)]
    public const string WITHDRAW = 'withdraw';
}
