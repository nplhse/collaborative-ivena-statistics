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

        $rawId = $raw->getId();
        if (null !== $rawId) {
            $this->messageBus->dispatch(new BackfillAllocationsForIndicationRawMessage($rawId));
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

        $raw->setReviewStatus(IndicationRawReviewStatus::Matched);
        $raw->setReviewedAt($this->clock->now());
        $raw->setReviewedBy($user);
        $this->applyComment($raw, $comment);
        $this->em->flush();
        $this->metrics?->count(MetricCatalog::REVIEW_DECISIONS, ['area' => 'indication', 'action' => 'approve_match']);

        $rawId = $raw->getId();
        if (null !== $rawId) {
            $this->messageBus->dispatch(new BackfillAllocationsForIndicationRawMessage($rawId));
        }
    }

    public function rejectMatch(IndicationRaw $raw, User $user, ?string $comment = null): void
    {
        $this->denyUnlessGranted(IndicationRawReviewVoter::REVIEW, $raw);

        $raw->clearMatchAssignment();
        $raw->setReviewStatus(IndicationRawReviewStatus::Unreviewed);
        $raw->setReviewedAt($this->clock->now());
        $raw->setReviewedBy($user);
        $this->applyComment($raw, $comment);
        $this->em->flush();
        $this->metrics?->count(MetricCatalog::REVIEW_DECISIONS, ['area' => 'indication', 'action' => 'reject_match']);
    }

    public function reviewNotMatchable(IndicationRaw $raw, User $user, ?string $comment = null): void
    {
        $this->denyUnlessGranted(IndicationRawReviewVoter::REVIEW, $raw);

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
