<?php

declare(strict_types=1);

namespace App\User\Application\Explore;

final readonly class ProfileActivityPage
{
    public const int PAGE_SIZE = 20;

    /**
     * @param list<ProfileActivity> $items
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
        public int $pageSize = self::PAGE_SIZE,
    ) {
    }

    public function hasMore(): bool
    {
        return null !== $this->nextCursor;
    }

    public function nextFrameId(): ?string
    {
        if (null === $this->nextCursor) {
            return null;
        }

        return ProfileActivityCursor::frameId($this->nextCursor);
    }
}
