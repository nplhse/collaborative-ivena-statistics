<?php

declare(strict_types=1);

namespace App\User\UI\Console\Command;

use App\User\Application\AdministrativeUser\AdministrativeUserService;
use App\User\Application\AdministrativeUser\UserNotDeletableException;
use App\User\Domain\Entity\User;
use App\User\Domain\Security\UserRole;
use App\User\UI\Console\ConsoleUserArgument;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:user:delete',
    description: 'Delete an existing user identified by ID (asks for confirmation).',
)]
final readonly class DeleteUserCommand
{
    public function __construct(
        private AdministrativeUserService $administrativeUsers,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        InputInterface $input,
        #[Argument(description: ConsoleUserArgument::DESCRIPTION, name: 'user')]
        string $userArgument,
    ): int {
        if (!$input->isInteractive()) {
            $io->error('This command must be run interactively.');

            return Command::FAILURE;
        }

        $io->title('Delete user');

        $userId = ConsoleUserArgument::id($userArgument);
        if (null === $userId) {
            $io->error(ConsoleUserArgument::invalidMessage($userArgument));

            return Command::INVALID;
        }

        $user = $this->administrativeUsers->findById($userId);
        if (!$user instanceof User) {
            $io->error(ConsoleUserArgument::unknownMessage($userId));

            return Command::FAILURE;
        }

        $username = $user->getUserIdentifier();
        $email = $user->getEmail() ?? '—';

        if (\in_array(UserRole::ADMIN, $user->getRoles(), true)
            && !$this->administrativeUsers->hasOtherActiveAdministrator($user)) {
            $io->error(UserNotDeletableException::LAST_ADMINISTRATOR);

            return Command::FAILURE;
        }

        if (!$user->getHospitals()->isEmpty()) {
            $io->error(UserNotDeletableException::OWNS_HOSPITALS);

            return Command::FAILURE;
        }

        $history = $this->administrativeUsers->history($user);
        if ([] !== $history) {
            $io->error(UserNotDeletableException::hasHistory($history)->getMessage());
            $io->table(['Reference', 'Rows'], array_map(
                static fn (string $reference, int $rows): array => [$reference, $rows],
                array_keys($history),
                $history,
            ));
            $io->note('Remove the account with "Remove account" in the admin instead; it pseudonymises the account and keeps its records (ADR 052).');

            return Command::FAILURE;
        }

        $confirmed = $io->confirm(
            sprintf('Delete user "%s" (%s)? This cannot be undone.', $username, $email),
            false,
        );
        if (!$confirmed) {
            $io->warning('Aborted.');

            return Command::SUCCESS;
        }

        try {
            $this->administrativeUsers->delete($user);
        } catch (UserNotDeletableException $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }

        $io->success(sprintf('Deleted user "%s".', $username));

        return Command::SUCCESS;
    }
}
