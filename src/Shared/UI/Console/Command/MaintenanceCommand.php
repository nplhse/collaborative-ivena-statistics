<?php

declare(strict_types=1);

namespace App\Shared\UI\Console\Command;

use App\Shared\Infrastructure\Maintenance\MaintenanceMode;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Switches the maintenance mode (#1680, ADR 046). Deployer runs `on` before the migrations and `off` after the
 * switch to the new release, unless the deploy keeps it on for the one-time commands. `read-only` switches to the
 * read-only mode, in which administrators can read but not change anything (amendment of ADR 057); `on` switches
 * back to the normal maintenance mode. Each switch is logged, so the
 * planned outage is documented in Sentry Logs with its release (#2588, ADR 056). The logs are warnings because only
 * warnings of the main channel reach Sentry.
 *
 * @psalm-suppress UnusedClass Registered through #[AsCommand].
 */
#[AsCommand(
    name: 'app:maintenance',
    description: 'Switch the maintenance mode on, to read-only or off, or show its status. While it is on, only administrators can use the application.',
)]
final readonly class MaintenanceCommand
{
    private const array ACTIONS = ['on', 'read-only', 'off', 'status'];

    /** @psalm-suppress PossiblyUnusedMethod Symfony autowires this service */
    public function __construct(
        private MaintenanceMode $maintenanceMode,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument(description: 'on, read-only, off or status', suggestedValues: self::ACTIONS)]
        string $action = 'status',
    ): int {
        switch ($action) {
            case 'on':
                if (!$this->maintenanceMode->isEnabled() || $this->maintenanceMode->isReadOnly()) {
                    $this->maintenanceMode->enable();
                    $this->logger->warning('maintenance.enabled');
                }
                break;
            case 'read-only':
                if (!$this->maintenanceMode->isReadOnly()) {
                    $this->maintenanceMode->enableReadOnly();
                    $this->logger->warning('maintenance.read_only_enabled');
                }
                break;
            case 'off':
                $since = $this->maintenanceMode->enabledSince();
                if ($since instanceof \DateTimeImmutable) {
                    $this->maintenanceMode->disable();
                    $this->logger->warning('maintenance.disabled', ['since' => $since->format(\DATE_ATOM)]);
                }
                break;
            case 'status':
                break;
            default:
                $io->error(\sprintf('Unknown action "%s". Use on, read-only, off or status.', $action));

                return Command::INVALID;
        }

        $since = $this->maintenanceMode->enabledSince();
        if (!$since instanceof \DateTimeImmutable) {
            $io->success('Maintenance mode is off.');
        } elseif ($this->maintenanceMode->isReadOnly()) {
            $io->warning(\sprintf(
                'Maintenance mode is on in read-only mode since %s UTC. Administrators can read but not change anything through the web interface. Switch to the normal maintenance mode with "bin/console app:maintenance on", or off with "bin/console app:maintenance off".',
                $since->format('Y-m-d H:i:s'),
            ));
        } else {
            $io->warning(\sprintf(
                'Maintenance mode is on since %s UTC. Only administrators can use the application. Switch it off with "bin/console app:maintenance off".',
                $since->format('Y-m-d H:i:s'),
            ));
        }

        return Command::SUCCESS;
    }
}
