<?php

declare(strict_types=1);

namespace App\Allocation\Application\Indication;

use App\Allocation\Application\Message\BackfillAllocationsForIndicationRawMessage;
use App\Allocation\Domain\Entity\IndicationNormalized;
use App\Allocation\Domain\Entity\IndicationRaw;
use App\Allocation\Domain\Enum\IndicationRawReviewStatus;
use App\Allocation\Infrastructure\Security\Voter\IndicationRawReviewVoter;
use App\Shared\Infrastructure\Monitoring\Metrics\MetricCatalog;
use App\Shared\Infrastructure\Monitoring\Metrics\OperationalMetrics;
use App\User\Domain\Entity\User;
use App\User\Domain\Security\UserRole;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final readonly class IndicationRawReviewService
{
    public function __construct(
        private EntityManagerInterface $em,
        private AuthorizationCheckerInterface $authorizationChecker,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
        private ?OperationalMetrics $metrics = null,
    ) {
    }

    public function proposeMatch(IndicationRaw $raw, IndicationNormalized $target, User $user): void
    {
        $this->denyUnlessGranted(IndicationRawReviewVoter::EDIT_MATCH);

        // A new proposal on an item awaiting review would let a second person replace the target and then
        // approve it alone (#1868). Disagreeing reviewers reject first.
        if (IndicationRawReviewStatus::Unreviewed !== $raw->getReviewStatus()) {
            throw new IndicationRawReviewRefused(IndicationRawReviewRefused::NOT_UNREVIEWED, 'Only unreviewed indications can get a proposed match.');
        }

        if (!$raw->getFirstMatchedBy() instanceof User) {
            $raw->setFirstMatchedBy($user);
            $raw->setFirstMatchedAt($this->clock->now());
        }

        $raw->setTarget($target);
        $raw->setReviewStatus(IndicationRawReviewStatus::NeedsReview);
        $this->em->flush();
        $this->metrics?->count(MetricCatalog::REVIEW_DECISIONS, ['area' => 'indication', 'action' => 'propose_match']);
    }

    public function matchAndApprove(IndicationRaw $raw, IndicationNormalized $target, User $user, ?string $comment = null): void
    {
        if (!$this->authorizationChecker->isGranted(UserRole::ADMIN)) {
            throw new AccessDeniedException();
        }

        $this->denyUnlessGranted(IndicationRawReviewVoter::EDIT_MATCH);

        if (!\in_array($raw->getReviewStatus(), [IndicationRawReviewStatus::Unreviewed, IndicationRawReviewStatus::NeedsReview], true)) {
            throw new IndicationRawReviewRefused(IndicationRawReviewRefused::CANNOT_MATCH_DIRECTLY, 'Indication raw cannot be directly matched from its current status.');
        }

        $raw->setFirstMatchedBy($user);
        $raw->setFirstMatchedAt($this->clock->now());
        $raw->setTarget($target);
        $raw->setReviewStatus(IndicationRawReviewStatus::Matched);
        $raw->setReviewedAt($this->clock->now());
        $raw->setReviewedBy($user);
        $this->applyComment($raw, $comment);
        $this->em->flush();
        $this->metrics?->count(MetricCatalog::REVIEW_DECISIONS, ['area' => 'indication', 'action' => 'match_and_approve']);

        $this->dispatchBackfill($raw);
    }

    /**
     * Replaces the target of an approved match (#3456). An administrator corrects it directly. The correction of a
     * reviewer needs the approval of another person, and the approved match stays in use until then.
     */
    public function correctMatch(IndicationRaw $raw, IndicationNormalized $target, User $user, ?string $comment = null): void
    {
        $this->denyUnlessGranted(IndicationRawReviewVoter::EDIT_MATCH);

        if (IndicationRawReviewStatus::Matched !== $raw->getReviewStatus()) {
            throw new IndicationRawReviewRefused(IndicationRawReviewRefused::NOT_MATCHED, 'Only an approved match can be corrected.');
        }

        if ($target === $raw->getTarget()) {
            throw new IndicationRawReviewRefused(IndicationRawReviewRefused::SAME_TARGET, 'The correction has the same target as the approved match.');
        }

        $isAdmin = $this->authorizationChecker->isGranted(UserRole::ADMIN);
        $now = $this->clock->now();
        $raw->setFirstMatchedBy($user);
        $raw->setFirstMatchedAt($now);
        if ($isAdmin) {
            $raw->setTarget($target);
            $raw->setReviewedAt($now);
            $raw->setReviewedBy($user);
        } else {
            $raw->proposeCorrection($target);
        }
        $this->applyComment($raw, $comment);
        $this->em->flush();
        $this->metrics?->count(MetricCatalog::REVIEW_DECISIONS, ['area' => 'indication', 'action' => $isAdmin ? 'correct_match' : 'propose_correction']);

        if ($isAdmin) {
            $this->dispatchBackfill($raw);
        }
    }

    /**
     * @param IndicationNormalized|null $confirmedTarget the target the reviewer saw; approval fails if it differs
     *                                                   from the proposal (#1868)
     */
    public function approveMatch(IndicationRaw $raw, User $user, ?string $comment = null, ?IndicationNormalized $confirmedTarget = null): void
    {
        $this->denyUnlessGranted(IndicationRawReviewVoter::REVIEW, $raw);

        if (IndicationRawReviewStatus::NeedsReview !== $raw->getReviewStatus()) {
            throw new IndicationRawReviewRefused(IndicationRawReviewRefused::NOT_AWAITING_REVIEW, 'Indication raw is not awaiting review approval.');
        }

        if (!$raw->getTarget() instanceof IndicationNormalized) {
            throw new IndicationRawReviewRefused(IndicationRawReviewRefused::NO_PROPOSED_TARGET, 'Indication raw has no proposed target.');
        }

        if ($confirmedTarget instanceof IndicationNormalized && $confirmedTarget !== $raw->getTarget()) {
            throw new IndicationRawReviewRefused(IndicationRawReviewRefused::TARGET_CHANGED, 'The approved target differs from the proposed one.');
        }

        $raw->setTarget($raw->getTarget());
        $raw->setReviewStatus(IndicationRawReviewStatus::Matched);
        $raw->setReviewedAt($this->clock->now());
        $raw->setReviewedBy($user);
        $this->applyComment($raw, $comment);
        $this->em->flush();
        $this->metrics?->count(MetricCatalog::REVIEW_DECISIONS, ['area' => 'indication', 'action' => 'approve_match']);

        $this->dispatchBackfill($raw);
    }

    public function rejectMatch(IndicationRaw $raw, User $user, ?string $comment = null): void
    {
        $this->denyUnlessGranted(IndicationRawReviewVoter::REVIEW, $raw);

        if (IndicationRawReviewStatus::NeedsReview !== $raw->getReviewStatus()) {
            throw new IndicationRawReviewRefused(IndicationRawReviewRefused::NOT_AWAITING_REVIEW, 'Only a proposed match can be rejected.');
        }

        if ($raw->hasPendingCorrection()) {
            // Rejecting a correction confirms the approved match.
            $raw->setTarget($raw->getNormalized());
            $raw->setFirstMatchedBy($user);
            $raw->setFirstMatchedAt($this->clock->now());
            $raw->setReviewStatus(IndicationRawReviewStatus::Matched);
        } else {
            $raw->clearMatchAssignment();
            $raw->setReviewStatus(IndicationRawReviewStatus::Unreviewed);
        }
        $raw->setReviewedAt($this->clock->now());
        $raw->setReviewedBy($user);
        $this->applyComment($raw, $comment);
        $this->em->flush();
        $this->metrics?->count(MetricCatalog::REVIEW_DECISIONS, ['area' => 'indication', 'action' => 'reject_match']);
    }

    public function reviewNotMatchable(IndicationRaw $raw, User $user, ?string $comment = null): void
    {
        $this->denyUnlessGranted(IndicationRawReviewVoter::REVIEW, $raw);

        $this->denyUnlessClosable($raw);
        $raw->clearMatchAssignment();
        $raw->setReviewStatus(IndicationRawReviewStatus::NotMatchable);
        $raw->setReviewedAt($this->clock->now());
        $raw->setReviewedBy($user);
        $this->applyComment($raw, $comment);
        $this->em->flush();
        $this->metrics?->count(MetricCatalog::REVIEW_DECISIONS, ['area' => 'indication', 'action' => 'not_matchable']);
    }

    public function reviewIgnore(IndicationRaw $raw, User $user, ?string $comment = null): void
    {
        $this->denyUnlessGranted(IndicationRawReviewVoter::REVIEW, $raw);

        $this->denyUnlessClosable($raw);
        $raw->clearMatchAssignment();
        $raw->setReviewStatus(IndicationRawReviewStatus::Ignored);
        $raw->setReviewedAt($this->clock->now());
        $raw->setReviewedBy($user);
        $this->applyComment($raw, $comment);
        $this->em->flush();
        $this->metrics?->count(MetricCatalog::REVIEW_DECISIONS, ['area' => 'indication', 'action' => 'ignore']);
    }

    public function reopenForReview(IndicationRaw $raw, User $_user, ?string $comment = null): void
    {
        $this->denyUnlessGranted(IndicationRawReviewVoter::EDIT_MATCH);

        if (!\in_array($raw->getReviewStatus(), [IndicationRawReviewStatus::Ignored, IndicationRawReviewStatus::NotMatchable], true)) {
            throw new IndicationRawReviewRefused(IndicationRawReviewRefused::CANNOT_REOPEN, 'Only ignored or not matchable indications can be reopened.');
        }

        $raw->clearMatchAssignment();
        $raw->setReviewStatus(IndicationRawReviewStatus::Unreviewed);
        $raw->setReviewedAt(null);
        $raw->setReviewedBy(null);
        $this->applyComment($raw, $comment);
        $this->em->flush();
        $this->metrics?->count(MetricCatalog::REVIEW_DECISIONS, ['area' => 'indication', 'action' => 'reopen']);
    }

    public function saveComment(IndicationRaw $raw, ?string $comment): void
    {
        if (
            !$this->authorizationChecker->isGranted(IndicationRawReviewVoter::EDIT_MATCH)
            && !$this->authorizationChecker->isGranted(IndicationRawReviewVoter::REVIEW, $raw)
        ) {
            throw new AccessDeniedException();
        }

        $raw->setReviewComment($comment);
        $this->em->flush();
    }

    private function dispatchBackfill(IndicationRaw $raw): void
    {
        $rawId = $raw->getId();
        if (null !== $rawId) {
            $this->messageBus->dispatch(new BackfillAllocationsForIndicationRawMessage($rawId));
        }
    }

    private function denyUnlessClosable(IndicationRaw $raw): void
    {
        // Closing an item with an approved match would remove the match, while the allocations keep it.
        if (!$raw->getReviewStatus()->isOpen()) {
            throw new IndicationRawReviewRefused(IndicationRawReviewRefused::ALREADY_DECIDED, 'Only an open indication can be closed without a match.');
        }

        if ($raw->hasPendingCorrection()) {
            throw new IndicationRawReviewRefused(IndicationRawReviewRefused::CORRECTION_PENDING, 'A pending correction can only be approved or rejected.');
        }
    }

    private function applyComment(IndicationRaw $raw, ?string $comment): void
    {
        if (null !== $comment && '' !== trim($comment)) {
            $raw->setReviewComment($comment);
        }
    }

    private function denyUnlessGranted(string $attribute, ?IndicationRaw $subject = null): void
    {
        if (!$this->authorizationChecker->isGranted($attribute, $subject)) {
            throw new AccessDeniedException();
        }
    }
}
