<?php

declare(strict_types=1);

namespace App\Shared\Application\Health;

use App\Shared\Infrastructure\Monitoring\Health\DatabaseHealthQuery;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

final readonly class HealthCheckService
{
    /**
     * @param iterable<HealthCheckContributorInterface> $contributors
     *
     * @psalm-suppress PossiblyUnusedMethod
     */
    public function __construct(
        private DatabaseHealthQuery $database,
        #[Autowire(param: 'app.version')]
        private string $appVersion,
        #[AutowireIterator(HealthCheckContributorInterface::TAG)]
        private iterable $contributors = [],
    ) {
    }

    public function check(): HealthCheckReport
    {
        if (null !== $this->database->ping()) {
            return new HealthCheckReport(
                HealthCheckStatus::Unhealthy,
                $this->appVersion,
                [
                    'database' => 'unreachable',
                    'messenger_failed' => 'skipped',
                ],
                statuses: ['database' => HealthCheckStatus::Unhealthy],
                checksSkipped: true,
            );
        }

        $status = HealthCheckStatus::Healthy;
        $checks = ['database' => 'ok'];
        $statuses = ['database' => HealthCheckStatus::Healthy];
        $failedCount = $this->database->countFailedMessages();

        if ($failedCount > 0) {
            $checks['messenger_failed'] = sprintf('%d failed message(s)', $failedCount);
            $status = HealthCheckStatus::Degraded;
        } else {
            $checks['messenger_failed'] = 'ok';
        }
        $statuses['messenger_failed'] = $status;

        $publicKeys = [];
        foreach ($this->contributors as $contributor) {
            $result = $contributor->check();
            $checks[$result->key] = $result->value;
            $statuses[$result->key] = $result->status;
            $status = $status->worst($result->status);

            if ($result->public) {
                $publicKeys[] = $result->key;
            }
        }

        return new HealthCheckReport($status, $this->appVersion, $checks, $publicKeys, $statuses);
    }
}
