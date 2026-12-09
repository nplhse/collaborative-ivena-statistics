<?php

declare(strict_types=1);

namespace App\Shared\UI\Console\Command;

use App\Shared\Application\Health\HealthCheckReport;
use App\Shared\Application\Health\HealthCheckService;
use App\Shared\Application\Health\HealthCheckStatus;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Runs the checks of `GET /health` locally through the shared `HealthCheckService` (#953). Unlike the public endpoint,
 * the console shows every check with its value and the application version, like the admin dashboard.
 *
 * Exit codes follow the overall status, so scripts can tell a warning from an outage: 0 healthy, 1 degraded,
 * 2 unhealthy.
 *
 * @psalm-suppress UnusedClass Registered through #[AsCommand].
 */
#[AsCommand(
    name: 'app:check:health',
    description: 'Run the application health checks of GET /health locally and show every result (read-only). Exit codes: 0=healthy, 1=degraded, 2=unhealthy, 3=invalid options.',
)]
final readonly class CheckHealthCommand
{
    public const int EXIT_DEGRADED = 1;

    public const int EXIT_UNHEALTHY = 2;

    public const int EXIT_INVALID = 3;

    private const array FORMATS = ['table', 'json'];

    /** @psalm-suppress PossiblyUnusedMethod Symfony autowires this service */
    public function __construct(
        private HealthCheckService $healthCheckService,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option(description: 'Output format: table or json', suggestedValues: self::FORMATS)]
        string $format = 'table',
    ): int {
        if (!\in_array($format, self::FORMATS, true)) {
            $io->error(sprintf('Unknown format "%s". Use table or json.', $format));

            return self::EXIT_INVALID;
        }

        $report = $this->healthCheckService->check();

        if ('json' === $format) {
            $io->writeln(json_encode($this->toJson($report), \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT));

            return $this->exitCode($report->status);
        }

        $io->title('Application health');
        $io->table(['Check', 'Status', 'Result'], $this->rows($report));

        if ($report->checksSkipped) {
            $io->note('The database is unreachable, so the other checks were not executed.');
        }

        $summary = sprintf('Overall status: %s (version %s).', $report->status->value, $report->version);
        match ($report->status) {
            HealthCheckStatus::Healthy => $io->success($summary),
            HealthCheckStatus::Degraded => $io->warning($summary),
            HealthCheckStatus::Unhealthy => $io->error($summary),
        };

        return $this->exitCode($report->status);
    }

    /**
     * @return list<array{string, string, string}>
     */
    private function rows(HealthCheckReport $report): array
    {
        $rows = [];
        foreach ($report->checks as $key => $value) {
            $rows[] = [$key, $this->statusLabel($report, $key), $value];
        }

        return $rows;
    }

    private function statusLabel(HealthCheckReport $report, string $key): string
    {
        return $report->wasExecuted($key) ? $report->statusOf($key)->value : 'not executed';
    }

    /**
     * @return array{status: string, version: string, checks_skipped: bool, checks: array<string, array{status: string, result: string}>}
     */
    private function toJson(HealthCheckReport $report): array
    {
        $checks = [];
        foreach ($report->checks as $key => $value) {
            $checks[$key] = ['status' => $this->statusLabel($report, $key), 'result' => $value];
        }

        return [
            'status' => $report->status->value,
            'version' => $report->version,
            'checks_skipped' => $report->checksSkipped,
            'checks' => $checks,
        ];
    }

    private function exitCode(HealthCheckStatus $status): int
    {
        return match ($status) {
            HealthCheckStatus::Healthy => Command::SUCCESS,
            HealthCheckStatus::Degraded => self::EXIT_DEGRADED,
            HealthCheckStatus::Unhealthy => self::EXIT_UNHEALTHY,
        };
    }
}
