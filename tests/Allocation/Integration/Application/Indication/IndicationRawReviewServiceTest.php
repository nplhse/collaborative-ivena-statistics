<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Integration\Application\Indication;

use App\Allocation\Application\Indication\IndicationRawReviewRefused;
use App\Allocation\Application\Indication\IndicationRawReviewService;
use App\Allocation\Domain\Entity\IndicationNormalized;
use App\Allocation\Domain\Entity\IndicationRaw;
use App\Allocation\Domain\Enum\IndicationRawReviewStatus;
use App\Allocation\Infrastructure\Factory\IndicationNormalizedFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Repository\IndicationRawRepository;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use App\User\Domain\Security\UserRole;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class IndicationRawReviewServiceTest extends KernelTestCase
{
    use ClockSensitiveTrait;

    private IndicationRawReviewService $service;

    private IndicationRawRepository $repository;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->service = self::getContainer()->get(IndicationRawReviewService::class);
        $this->repository = self::getContainer()->get(IndicationRawRepository::class);
    }

    public function testProposeMatchRecordsTheFirstMatcherAndAwaitsReview(): void
    {
        self::mockTime('2026-06-01 08:15:00');
        $matcher = $this->reviewer();
        $normalized = IndicationNormalizedFactory::createOne(['code' => 712, 'name' => 'First Norm']);
        $raw = IndicationRawFactory::createOne(['code' => 712, 'name' => 'First Raw']);

        $this->login($matcher);
        $this->service->proposeMatch($raw, $normalized, $matcher);

        $reloaded = $this->repository->find($raw->getId());
        self::assertNotNull($reloaded);
        self::assertSame(
            [IndicationRawReviewStatus::NeedsReview, $normalized->getId(), $matcher->getId(), '2026-06-01 08:15'],
            [$reloaded->getReviewStatus(), $reloaded->getTarget()?->getId(), $reloaded->getFirstMatchedBy()?->getId(), $reloaded->getFirstMatchedAt()?->format('Y-m-d H:i')],
        );
    }

    public function testApproveMatchAcceptsTheProposalOfAnotherReviewer(): void
    {
        self::mockTime('2026-06-02 09:30:00');
        $proposer = $this->reviewer();
        $reviewer = $this->reviewer();
        $normalized = IndicationNormalizedFactory::createOne(['code' => 713, 'name' => 'Approve Norm']);
        $raw = IndicationRawFactory::createOne([
            'code' => 713,
            'name' => 'Approve Raw',
            'target' => $normalized,
            'firstMatchedBy' => $proposer,
            'firstMatchedAt' => new \DateTimeImmutable('2026-06-01 08:00:00'),
            'reviewStatus' => IndicationRawReviewStatus::NeedsReview,
        ]);

        $this->login($reviewer);
        $this->service->approveMatch($raw, $reviewer, 'Fits');

        $reloaded = $this->repository->find($raw->getId());
        self::assertNotNull($reloaded);
        self::assertSame(
            [IndicationRawReviewStatus::Matched, $normalized->getId(), $proposer->getId(), $reviewer->getId(), '2026-06-02 09:30', 'Fits'],
            [$reloaded->getReviewStatus(), $reloaded->getTarget()?->getId(), $reloaded->getFirstMatchedBy()?->getId(), $reloaded->getReviewedBy()?->getId(), $reloaded->getReviewedAt()?->format('Y-m-d H:i'), $reloaded->getReviewComment()],
        );
    }

    public function testApproveMatchRefusesATargetOtherThanTheProposal(): void
    {
        $proposed = IndicationNormalizedFactory::createOne(['code' => 716, 'name' => 'Proposed Norm']);
        $other = IndicationNormalizedFactory::createOne(['code' => 717, 'name' => 'Other Norm']);
        $raw = IndicationRawFactory::createOne([
            'code' => 716,
            'name' => 'Swap Raw',
            'target' => $proposed,
            'firstMatchedBy' => $this->reviewer(),
            'reviewStatus' => IndicationRawReviewStatus::NeedsReview,
        ]);
        $reviewer = $this->reviewer();
        $this->login($reviewer);

        try {
            $this->service->approveMatch($raw, $reviewer, null, $other);
            self::fail('Approving another target than the proposed one must fail.');
        } catch (IndicationRawReviewRefused $refused) {
            self::assertSame(IndicationRawReviewRefused::TARGET_CHANGED, $refused->reason);
        }

        $reloaded = $this->repository->find($raw->getId());
        self::assertNotNull($reloaded);
        self::assertSame(
            [IndicationRawReviewStatus::NeedsReview, $proposed->getId(), null],
            [$reloaded->getReviewStatus(), $reloaded->getTarget()?->getId(), $reloaded->getReviewedBy()],
        );
    }

    public function testProposeMatchRefusesAnItemAwaitingReview(): void
    {
        $proposed = IndicationNormalizedFactory::createOne(['code' => 718, 'name' => 'First Proposal']);
        $raw = IndicationRawFactory::createOne([
            'code' => 718,
            'name' => 'Awaiting Raw',
            'target' => $proposed,
            'firstMatchedBy' => $this->reviewer(),
            'reviewStatus' => IndicationRawReviewStatus::NeedsReview,
        ]);
        $secondReviewer = $this->reviewer();
        $this->login($secondReviewer);

        $this->assertRefused(IndicationRawReviewRefused::NOT_UNREVIEWED, fn () => $this->service->proposeMatch($raw, IndicationNormalizedFactory::createOne(['code' => 719, 'name' => 'Replacement']), $secondReviewer));
    }

    public function testAnAdminMatchesAndApprovesInOneStep(): void
    {
        self::mockTime('2026-06-03 10:45:00');
        $admin = UserFactory::createOne(['roles' => [UserRole::USER, UserRole::PARTICIPANT, UserRole::REVIEW_INDICATIONS, UserRole::ADMIN]]);
        $normalized = IndicationNormalizedFactory::createOne(['code' => 714, 'name' => 'Fast Norm']);
        $raw = IndicationRawFactory::createOne(['code' => 714, 'name' => 'Fast Raw']);

        $this->login($admin);
        $this->service->matchAndApprove($raw, $normalized, $admin);

        $reloaded = $this->repository->find($raw->getId());
        self::assertNotNull($reloaded);
        self::assertSame(
            [IndicationRawReviewStatus::Matched, $normalized->getId(), $admin->getId(), $admin->getId(), '2026-06-03 10:45', '2026-06-03 10:45'],
            [$reloaded->getReviewStatus(), $reloaded->getTarget()?->getId(), $reloaded->getFirstMatchedBy()?->getId(), $reloaded->getReviewedBy()?->getId(), $reloaded->getFirstMatchedAt()?->format('Y-m-d H:i'), $reloaded->getReviewedAt()?->format('Y-m-d H:i')],
        );
    }

    public function testMatchAndApproveRefusesAClosedItem(): void
    {
        $admin = UserFactory::createOne(['roles' => [UserRole::USER, UserRole::PARTICIPANT, UserRole::REVIEW_INDICATIONS, UserRole::ADMIN]]);
        $normalized = IndicationNormalizedFactory::createOne(['code' => 715, 'name' => 'Closed Norm']);
        $raw = IndicationRawFactory::createOne(['code' => 715, 'name' => 'Closed Raw', 'reviewStatus' => IndicationRawReviewStatus::Ignored]);

        $this->login($admin);

        $this->assertRefused(IndicationRawReviewRefused::CANNOT_MATCH_DIRECTLY, fn () => $this->service->matchAndApprove($raw, $normalized, $admin));
    }

    public function testAnAdminCorrectsAnApprovedMatchDirectly(): void
    {
        $admin = UserFactory::createOne(['roles' => [UserRole::USER, UserRole::PARTICIPANT, UserRole::REVIEW_INDICATIONS, UserRole::ADMIN]]);
        [$raw, , $new] = $this->matchedRaw();
        $this->login($admin);

        $this->service->correctMatch($raw, $new, $admin);

        $this->assertMatch($raw, IndicationRawReviewStatus::Matched, target: 'New', normalized: 'New');
        self::assertSame($admin->getId(), $raw->getReviewedBy()?->getId());
    }

    public function testTheCorrectionOfAReviewerAppliesAfterAnotherPersonApprovedIt(): void
    {
        $proposer = $this->reviewer();
        $approver = $this->reviewer();
        [$raw, , $new] = $this->matchedRaw();

        $this->login($proposer);
        $this->service->correctMatch($raw, $new, $proposer);
        $this->assertMatch($raw, IndicationRawReviewStatus::NeedsReview, target: 'New', normalized: 'Old');

        try {
            $this->service->approveMatch($raw, $proposer);
            self::fail('The proposer must not approve the own correction.');
        } catch (AccessDeniedException) {
        }

        $this->login($approver);
        $this->service->approveMatch($raw, $approver);
        $this->assertMatch($raw, IndicationRawReviewStatus::Matched, target: 'New', normalized: 'New');
    }

    public function testRejectingACorrectionKeepsTheApprovedMatch(): void
    {
        $proposer = $this->reviewer();
        $approver = $this->reviewer();
        [$raw, , $new] = $this->matchedRaw();
        $this->login($proposer);
        $this->service->correctMatch($raw, $new, $proposer);

        $this->login($approver);
        $this->assertRefused(IndicationRawReviewRefused::CORRECTION_PENDING, fn () => $this->service->reviewIgnore($raw, $approver));
        $this->assertRefused(IndicationRawReviewRefused::CORRECTION_PENDING, fn () => $this->service->reviewNotMatchable($raw, $approver));
        $this->service->rejectMatch($raw, $approver);

        $this->assertMatch($raw, IndicationRawReviewStatus::Matched, target: 'Old', normalized: 'Old');
    }

    /**
     * A form that was opened before the approval must not remove the approved match (#3463).
     */
    public function testAnApprovedMatchCannotBeRejectedOrClosed(): void
    {
        $reviewer = $this->reviewer();
        [$raw] = $this->matchedRaw();
        $this->login($reviewer);

        $this->assertRefused(IndicationRawReviewRefused::NOT_AWAITING_REVIEW, fn () => $this->service->rejectMatch($raw, $reviewer));
        $this->assertRefused(IndicationRawReviewRefused::ALREADY_DECIDED, fn () => $this->service->reviewNotMatchable($raw, $reviewer));
        $this->assertRefused(IndicationRawReviewRefused::ALREADY_DECIDED, fn () => $this->service->reviewIgnore($raw, $reviewer));

        $this->assertMatch($raw, IndicationRawReviewStatus::Matched, target: 'Old', normalized: 'Old');
    }

    public function testCorrectMatchRefusesTheSameTargetAndAnOpenItem(): void
    {
        $reviewer = $this->reviewer();
        [$raw, $old] = $this->matchedRaw();
        $open = IndicationRawFactory::createOne(['code' => 721, 'name' => 'Open Raw']);
        $this->login($reviewer);

        $this->assertRefused(IndicationRawReviewRefused::SAME_TARGET, fn () => $this->service->correctMatch($raw, $old, $reviewer));
        $this->assertRefused(IndicationRawReviewRefused::NOT_MATCHED, fn () => $this->service->correctMatch($open, $old, $reviewer));
    }

    public function testProposeMatchDoesNotOverwriteExistingFirstMatcher(): void
    {
        $firstMatcher = $this->reviewer();
        $secondMatcher = $this->reviewer();
        $normalized = IndicationNormalizedFactory::createOne(['code' => 701, 'name' => 'Propose Norm']);
        $raw = IndicationRawFactory::createOne([
            'code' => 701,
            'name' => 'Propose Raw',
            'firstMatchedBy' => $firstMatcher,
            'firstMatchedAt' => new \DateTimeImmutable('2026-01-02 10:00:00'),
        ]);

        $this->login($secondMatcher);
        $this->service->proposeMatch($raw, $normalized, $secondMatcher);

        $reloaded = $this->repository->find($raw->getId());
        self::assertNotNull($reloaded);
        self::assertSame($firstMatcher->getId(), $reloaded->getFirstMatchedBy()?->getId());
        self::assertSame('2026-01-02 10:00', $reloaded->getFirstMatchedAt()?->format('Y-m-d H:i'));
        self::assertSame(IndicationRawReviewStatus::NeedsReview, $reloaded->getReviewStatus());
    }

    public function testRejectMatchClearsAssignmentAndResetsStatus(): void
    {
        $proposer = $this->reviewer();
        $reviewer = $this->reviewer();
        $normalized = IndicationNormalizedFactory::createOne(['code' => 702, 'name' => 'Reject Norm']);
        $raw = IndicationRawFactory::createOne([
            'code' => 702,
            'name' => 'Reject Raw',
            'target' => $normalized,
            'firstMatchedBy' => $proposer,
            'firstMatchedAt' => new \DateTimeImmutable('2026-01-02 10:00:00'),
            'reviewStatus' => IndicationRawReviewStatus::NeedsReview,
        ]);

        $this->login($reviewer);
        $this->service->rejectMatch($raw, $reviewer, 'Not a fit');

        $reloaded = $this->repository->find($raw->getId());
        self::assertNotNull($reloaded);
        self::assertSame(IndicationRawReviewStatus::Unreviewed, $reloaded->getReviewStatus());
        self::assertNull($reloaded->getTarget());
        self::assertSame('Not a fit', $reloaded->getReviewComment());
        self::assertSame($reviewer->getId(), $reloaded->getReviewedBy()?->getId());
    }

    public function testReviewNotMatchableClosesWithoutMatch(): void
    {
        $reviewer = $this->reviewer();
        $raw = IndicationRawFactory::createOne(['code' => 703, 'name' => 'NM Raw']);
        $this->login($reviewer);

        $this->service->reviewNotMatchable($raw, $reviewer);

        $reloaded = $this->repository->find($raw->getId());
        self::assertNotNull($reloaded);
        self::assertSame(IndicationRawReviewStatus::NotMatchable, $reloaded->getReviewStatus());
        self::assertNull($reloaded->getTarget());
    }

    public function testReviewIgnoreClosesWithTheComment(): void
    {
        $reviewer = $this->reviewer();
        $raw = IndicationRawFactory::createOne(['code' => 704, 'name' => 'Ignored Raw']);
        $this->login($reviewer);

        $this->service->reviewIgnore($raw, $reviewer, 'Low value');

        $reloaded = $this->repository->find($raw->getId());
        self::assertNotNull($reloaded);
        self::assertSame(IndicationRawReviewStatus::Ignored, $reloaded->getReviewStatus());
        self::assertNull($reloaded->getTarget());
        self::assertSame('Low value', $reloaded->getReviewComment());
    }

    public function testReopenForReviewResetsClosedItem(): void
    {
        $reviewer = $this->reviewer();
        $raw = IndicationRawFactory::createOne([
            'code' => 705,
            'name' => 'Reopen Raw',
            'reviewStatus' => IndicationRawReviewStatus::Ignored,
            'reviewedBy' => $reviewer,
            'reviewedAt' => new \DateTimeImmutable('2026-01-02 10:00:00'),
        ]);

        $this->login($reviewer);
        $this->service->reopenForReview($raw, $reviewer);

        $reloaded = $this->repository->find($raw->getId());
        self::assertNotNull($reloaded);
        self::assertSame(IndicationRawReviewStatus::Unreviewed, $reloaded->getReviewStatus());
        self::assertNull($reloaded->getReviewedBy());
        self::assertNull($reloaded->getReviewedAt());
    }

    public function testReopenForReviewThrowsForOpenStatus(): void
    {
        $reviewer = $this->reviewer();
        $raw = IndicationRawFactory::createOne(['code' => 706, 'name' => 'Still Open']);

        $this->login($reviewer);

        $this->assertRefused(IndicationRawReviewRefused::CANNOT_REOPEN, fn () => $this->service->reopenForReview($raw, $reviewer));
    }

    public function testSaveCommentRequiresReviewPermission(): void
    {
        $participant = UserFactory::createOne(['roles' => [UserRole::USER, UserRole::PARTICIPANT]]);
        $raw = IndicationRawFactory::createOne(['code' => 707, 'name' => 'Comment Raw']);

        $this->login($participant);

        $this->expectException(AccessDeniedException::class);
        $this->service->saveComment($raw, 'Nope');
    }

    public function testSaveCommentPersistsForReviewer(): void
    {
        $reviewer = $this->reviewer();
        $raw = IndicationRawFactory::createOne(['code' => 708, 'name' => 'Save Comment Raw']);

        $this->login($reviewer);
        $this->service->saveComment($raw, 'Saved note');

        $reloaded = $this->repository->find($raw->getId());
        self::assertNotNull($reloaded);
        self::assertSame('Saved note', $reloaded->getReviewComment());
    }

    public function testMatchAndApproveRequiresAdmin(): void
    {
        $reviewer = $this->reviewer();
        $normalized = IndicationNormalizedFactory::createOne(['code' => 709, 'name' => 'Admin Norm']);
        $raw = IndicationRawFactory::createOne(['code' => 709, 'name' => 'Admin Raw']);

        $this->login($reviewer);

        $this->expectException(AccessDeniedException::class);
        $this->service->matchAndApprove($raw, $normalized, $reviewer);
    }

    public function testApproveMatchRequiresNeedsReviewStatus(): void
    {
        $reviewer = $this->reviewer();
        $raw = IndicationRawFactory::createOne(['code' => 710, 'name' => 'Wrong Status Raw']);

        $this->login($reviewer);

        $this->assertRefused(IndicationRawReviewRefused::NOT_AWAITING_REVIEW, fn () => $this->service->approveMatch($raw, $reviewer));
    }

    public function testApproveMatchRequiresProposedTarget(): void
    {
        $reviewer = $this->reviewer();
        $raw = IndicationRawFactory::createOne([
            'code' => 711,
            'name' => 'No Target Raw',
            'reviewStatus' => IndicationRawReviewStatus::NeedsReview,
        ]);

        $this->login($reviewer);

        $this->assertRefused(IndicationRawReviewRefused::NO_PROPOSED_TARGET, fn () => $this->service->approveMatch($raw, $reviewer));
    }

    /**
     * @return array{IndicationRaw, IndicationNormalized, IndicationNormalized} the raw indication, its target "Old" and another entry "New"
     */
    private function matchedRaw(): array
    {
        $old = IndicationNormalizedFactory::createOne(['code' => 720, 'name' => 'Old']);
        $new = IndicationNormalizedFactory::createOne(['code' => 720, 'name' => 'New']);
        $raw = IndicationRawFactory::createOne([
            'code' => 720,
            'name' => 'Matched Raw',
            'target' => $old,
            'firstMatchedBy' => $this->reviewer(),
            'reviewedBy' => $this->reviewer(),
            'reviewStatus' => IndicationRawReviewStatus::Matched,
        ]);

        return [$raw, $old, $new];
    }

    private function assertMatch(IndicationRaw $raw, IndicationRawReviewStatus $status, string $target, string $normalized): void
    {
        self::getContainer()->get(EntityManagerInterface::class)->refresh($raw);
        self::assertSame(
            [$status, $target, $normalized],
            [$raw->getReviewStatus(), $raw->getTarget()?->getName(), $raw->getNormalized()?->getName()],
        );
    }

    private function assertRefused(string $reason, callable $step): void
    {
        try {
            $step();
            self::fail('The review step must be refused.');
        } catch (IndicationRawReviewRefused $refused) {
            self::assertSame($reason, $refused->reason);
        }
    }

    private function reviewer(): User
    {
        return UserFactory::createOne(['roles' => [UserRole::USER, UserRole::PARTICIPANT, UserRole::REVIEW_INDICATIONS]]);
    }

    private function login(User $user): void
    {
        self::getContainer()->get('security.token_storage')->setToken(
            new UsernamePasswordToken($user, 'main', $user->getRoles()),
        );
    }
}
