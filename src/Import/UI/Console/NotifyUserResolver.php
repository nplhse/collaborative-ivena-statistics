<?php

declare(strict_types=1);

namespace App\Import\UI\Console;

use App\User\Domain\Entity\User;
use App\User\Infrastructure\Repository\UserRepository;

/**
 * Resolves the --notify-user option of import commands to the user stored as run initiator.
 */
final readonly class NotifyUserResolver
{
    /** @psalm-suppress PossiblyUnusedMethod */
    public function __construct(
        private UserRepository $userRepository,
    ) {
    }

    /**
     * @param string|null $userId value of --notify-user: the integer ID of the user (#953)
     *
     * @return int|null user id, or null when the option was not given
     *
     * @throws \InvalidArgumentException when the value is no ID or no user has it
     */
    public function resolve(?string $userId): ?int
    {
        if (null === $userId) {
            return null;
        }

        $userId = trim($userId);
        if (!ctype_digit($userId) || 0 === (int) $userId) {
            throw new \InvalidArgumentException(\sprintf('--notify-user expects the ID of a user, not "%s".', $userId));
        }

        $user = $this->userRepository->find((int) $userId);
        if (!$user instanceof User || null === $user->getId()) {
            throw new \InvalidArgumentException(\sprintf('No user found with ID %d.', (int) $userId));
        }

        return $user->getId();
    }
}
