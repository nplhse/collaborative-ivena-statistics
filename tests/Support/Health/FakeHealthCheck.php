<?php

declare(strict_types=1);

namespace App\Tests\Support\Health;

use App\Shared\Application\Health\HealthCheckContributorInterface;
use App\Shared\Application\Health\HealthCheckResult;
use App\Shared\Application\Health\HealthCheckStatus;

/**
 * A contributed health check whose result a test sets, and that counts how often it ran.
 */
final class FakeHealthCheck implements HealthCheckContributorInterface
{
    public int $runs = 0;

    private HealthCheckStatus $status = HealthCheckStatus::Healthy;

    private string $value = 'ok';

    private string $key = 'scheduled_jobs';

    public function set(HealthCheckStatus $status, string $value = 'reason', string $key = 'scheduled_jobs'): void
    {
        $this->status = $status;
        $this->value = $value;
        $this->key = $key;
    }

    #[\Override]
    public function check(): HealthCheckResult
    {
        ++$this->runs;

        return new HealthCheckResult($this->key, $this->status, $this->value);
    }
}
