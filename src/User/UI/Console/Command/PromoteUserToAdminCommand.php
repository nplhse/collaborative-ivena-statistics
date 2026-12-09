<?php

declare(strict_types=1);

namespace App\User\UI\Console\Command;

use App\User\Application\AdministrativeUser\AdministrativeUserService;
use App\User\Domain\Entity\User;
use App\User\Domain\Security\UserRole;
use App\User\UI\Console\ConsoleUserArgument;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:user:promote-admin',
    description: 'Grant ROLE_ADMIN to an existing user identified by ID (asks for confirmation).',
)]
final readonly class PromoteUserToAdminCommand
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

        $io->title('Promote user to administrator');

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

        if (\in_array(UserRole::ADMIN, $user->getRoles(), true)) {
            $io->warning(sprintf('User "%s" already has administrator privileges.', $user->getUserIdentifier()));

            return Command::SUCCESS;
        }

        $confirmed = $io->confirm(sprintf(
            'Grant administrator privileges to "%s" (%s)?',
            $user->getUserIdentifier(),
            $user->getEmail() ?? '—',
        ), false);
        if (!$confirmed) {
            $io->warning('Aborted.');

            return Command::SUCCESS;
        }

        $this->administrativeUsers->promoteToAdmin($user);

        $io->success(sprintf('Granted ROLE_ADMIN to "%s".', $user->getUserIdentifier()));

        return Command::SUCCESS;
    }
}
