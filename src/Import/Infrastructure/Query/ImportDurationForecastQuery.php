<?php

declare(strict_types=1);

namespace App\Import\Infrastructure\Query;

use App\Import\Application\Contracts\ImportDurationForecastReaderInterface;
use App\Import\Application\DTO\ImportDurationForecast;
use App\Import\Application\Service\ImportCurrentStatus;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportRunStatus;
use App\Import\Domain\Enum\ImportType;
use App\Import\Infrastructure\Repository\ImportRunRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/** Forecasts the duration of an import from the last successful runs of the same type (#3365). */
final readonly class ImportDurationForecastQuery implements ImportDurationForecastReaderInterface
{
    private const int RECENT_RUNS = 50;

    public function __construct(
        private Connection $connection,
        private ImportRunRepository $runs,
        private ClockInterface $clock,
        private ImportCurrentStatus $currentStatus,
    ) {
    }

    #[\Override]
    public function forImport(Import $import): ?ImportDurationForecast
    {
        $type = $import->getType();
        if ($this->currentStatus->of($import)->isFinal() || !$type instanceof ImportType) {
            return null;
        }

        $runId = $import->getCurrentRunId();
        $submittedAt = ($runId instanceof Uuid ? $this->runs->findById($runId)?->getCreatedAt() : null) ?? $import->getCreatedAt();

        return ImportDurationForecast::fromRecentRuns(
            $this->recentRuns($type),
            (int) $import->getFileSize(),
            $this->clock->now()->getTimestamp() - $submittedAt->getTimestamp(),
        );
    }

    /** @return list<array{fileSize: int, seconds: int}> newest first */
    private function recentRuns(ImportType $type): array
    {
        $rows = $this->connection->fetchAllAssociative(
            <<<'SQL'
SELECT i.file_size, EXTRACT(EPOCH FROM run.finished_at - run.started_at) AS seconds
FROM import_run run
INNER JOIN import i ON i.id = run.import_id
WHERE i.type = :type
  AND run.status IN (:statuses)
  AND run.started_at IS NOT NULL
  AND run.finished_at IS NOT NULL
ORDER BY run.finished_at DESC
LIMIT :limit
SQL,
            [
                'type' => $type->value,
                'statuses' => [ImportRunStatus::Completed->value, ImportRunStatus::Partial->value],
                'limit' => self::RECENT_RUNS,
            ],
            ['statuses' => ArrayParameterType::STRING],
        );

        return array_map(static fn (array $row): array => [
            'fileSize' => (int) $row['file_size'],
            'seconds' => (int) $row['seconds'],
        ], $rows);
    }
}
