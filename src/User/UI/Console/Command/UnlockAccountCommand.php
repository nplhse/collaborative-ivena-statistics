<?php

declare(strict_types=1);

namespace App\User\UI\Console\Command;

use App\User\Domain\Entity\User;
use App\User\Infrastructure\Repository\UserRepository;
use App\User\Infrastructure\Security\AccountLock\AccountLock;
use App\User\UI\Console\ConsoleUserArgument;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Lifts the sign-in lock of an account (#2506) when the page Sign-in security in the admin area cannot be reached.
 * Writes the same audit entry as the button there.
 */
#[AsCommand(
    name: 'app:user:unlock',
    description: 'Lift the sign-in lock of a user identified by ID (asks for confirmation).',
)]
final readonly class UnlockAccountCommand
{
    public function __construct(
        private UserRepository $userRepository,
        private AccountLock $accountLock,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument(description: ConsoleUserArgument::DESCRIPTION, name: 'user')]
        string $userArgument,
    ): int {
        $userId = ConsoleUserArgument::id($userArgument);
        if (null === $userId) {
            $io->error(ConsoleUserArgument::invalidMessage($userArgument));

            return Command::INVALID;
        }

        $user = $this->userRepository->find($userId);
        if (!$user instanceof User) {
            $io->error(ConsoleUserArgument::unknownMessage($userId));

            return Command::FAILURE;
        }
        $username = $user->getUserIdentifier();

        if (!$user->isLoginLockedAt($this->clock->now())) {
            $io->note(\sprintf('Sign-in of "%s" is not locked.', $username));

            return Command::SUCCESS;
        }

        if (!$io->confirm(\sprintf('Lift the sign-in lock of "%s"?', $username), false)) {
            $io->warning('Aborted.');

            return Command::SUCCESS;
        }

        $this->accountLock->unlock($user);
        $io->success(\sprintf('The sign-in lock of "%s" is lifted.', $username));

        return Command::SUCCESS;
    }
}
