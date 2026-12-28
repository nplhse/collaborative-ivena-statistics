<?php

declare(strict_types=1);

namespace App\User\Application\Explore;

final readonly class UserProfileView
{
    /**
     * @param list<UserHospitalSummary> $hospitals
     * @param list<ProfileActivity>     $activities
     */
    public function __construct(
        public string $username,
        public bool $isAdmin,
        public bool $isParticipant,
        public bool $isBoardMember,
        public bool $isUserOnly,
        public bool $isSelf,
        public \DateTimeImmutable $createdAt,
        public array $hospitals,
        public int $successfulImportCount,
        public int $publishedPostCount,
        public int $commentCount,
        public array $activities,
        public ?string $activityNextCursor,
        public ?int $userId = null,
        public ?string $displayName = null,
    ) {
    }

    public function hasMoreActivities(): bool
    {
        return null !== $this->activityNextCursor;
    }

    public function activityNextFrameId(): ?string
    {
        if (null === $this->activityNextCursor) {
            return null;
        }

        return ProfileActivityCursor::frameId($this->activityNextCursor);
    }
}
