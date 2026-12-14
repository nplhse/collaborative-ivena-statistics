<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\Application\Indication;

use App\Allocation\Application\Indication\IndicationRawReviewActivities;
use App\Allocation\Domain\Entity\IndicationRaw;
use App\Allocation\Domain\Enum\IndicationRawReviewStatus;
use App\User\Domain\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Users 1 and 2 propose and review; user 3 is a bystander. The viewer's own steps are never shown (#1348).
 */
final class IndicationRawReviewActivitiesTest extends TestCase
{
    /**
     * @param list<array{string, int}> $expected label and user id
     */
    #[DataProvider('activityProvider')]
    public function testTheActivitiesOfOtherUsersAreListed(?int $proposer, ?int $reviewer, IndicationRawReviewStatus $status, ?int $viewer, array $expected): void
    {
        $raw = new IndicationRaw();
        $raw->setReviewStatus($status);
        if (null !== $proposer) {
            $raw->setFirstMatchedBy($this->user($proposer));
            $raw->setFirstMatchedAt(new \DateTimeImmutable('2026-06-01 08:00'));
        }
        if (null !== $reviewer) {
            $raw->setReviewedBy($this->user($reviewer));
            $raw->setReviewedAt(new \DateTimeImmutable('2026-06-02 09:00'));
        }

        $activities = IndicationRawReviewActivities::byOtherUsers($raw, null === $viewer ? null : $this->user($viewer));

        self::assertSame($expected, array_map(
            static fn (array $activity): array => [$activity['label'], (int) $activity['user']->getId()],
            $activities,
        ));
    }

    /**
     * @return array<string, array{proposer: ?int, reviewer: ?int, status: IndicationRawReviewStatus, viewer: ?int, expected: list<array{string, int}>}>
     */
    public static function activityProvider(): array
    {
        $proposed = 'label.indication.match_proposed_by';

        return [
            'untouched' => ['proposer' => null, 'reviewer' => null, 'status' => IndicationRawReviewStatus::Unreviewed, 'viewer' => 3, 'expected' => []],
            'a proposal of someone else' => ['proposer' => 1, 'reviewer' => null, 'status' => IndicationRawReviewStatus::NeedsReview, 'viewer' => 3, 'expected' => [[$proposed, 1]]],
            'the own proposal' => ['proposer' => 1, 'reviewer' => null, 'status' => IndicationRawReviewStatus::NeedsReview, 'viewer' => 1, 'expected' => []],
            'approved by a second reviewer' => ['proposer' => 1, 'reviewer' => 2, 'status' => IndicationRawReviewStatus::Matched, 'viewer' => 3, 'expected' => [[$proposed, 1], ['label.indication.review_approved_by', 2]]],
            'the own approval' => ['proposer' => 1, 'reviewer' => 2, 'status' => IndicationRawReviewStatus::Matched, 'viewer' => 2, 'expected' => [[$proposed, 1]]],
            'matched and approved in one step' => ['proposer' => 1, 'reviewer' => 1, 'status' => IndicationRawReviewStatus::Matched, 'viewer' => 3, 'expected' => [['label.indication.review_approved_by', 1]]],
            'proposed again by the last reviewer' => ['proposer' => 1, 'reviewer' => 1, 'status' => IndicationRawReviewStatus::NeedsReview, 'viewer' => 3, 'expected' => [[$proposed, 1]]],
            'rejected' => ['proposer' => 1, 'reviewer' => 2, 'status' => IndicationRawReviewStatus::Unreviewed, 'viewer' => 3, 'expected' => [[$proposed, 1], ['label.indication.review_rejected_by', 2]]],
            'closed without a match' => ['proposer' => null, 'reviewer' => 2, 'status' => IndicationRawReviewStatus::Ignored, 'viewer' => 3, 'expected' => [['label.indication.reviewed_by', 2]]],
            'no viewer' => ['proposer' => 1, 'reviewer' => 2, 'status' => IndicationRawReviewStatus::NotMatchable, 'viewer' => null, 'expected' => [[$proposed, 1], ['label.indication.reviewed_by', 2]]],
        ];
    }

    public function testAStepWithoutATimeIsLeftOut(): void
    {
        $raw = new IndicationRaw();
        $raw->setReviewStatus(IndicationRawReviewStatus::Matched);
        $raw->setFirstMatchedBy($this->user(1));
        $raw->setReviewedBy($this->user(2));

        self::assertSame([], IndicationRawReviewActivities::byOtherUsers($raw, $this->user(3)));
    }

    private function user(int $id): User
    {
        $user = new User();
        new \ReflectionProperty(User::class, 'id')->setValue($user, $id);

        return $user;
    }
}
