<?php

declare(strict_types=1);

namespace App\User\Application\Explore;

final readonly class UserListItem
{
    /**
     * @param list<UserHospitalSummary> $hospitals
     */
    public function __construct(
        public string $username,
        public bool $isAdmin,
        public bool $isParticipant,
        public bool $isBoardMember,
        public bool $isUserOnly,
        public array $hospitals,
        public \DateTimeImmutable $createdAt,
        public ?int $userId = null,
        public ?string $displayName = null,
    ) {
    }
}
