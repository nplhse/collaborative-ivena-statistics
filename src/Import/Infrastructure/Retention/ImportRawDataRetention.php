<?php

declare(strict_types=1);

namespace App\Import\Infrastructure\Retention;

use App\Import\Application\Service\ImportFileStorage;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Infrastructure\Query\ImportQualityQuery;
use App\Import\Infrastructure\Repository\ImportRejectRepository;
use App\Shared\Infrastructure\Audit\AuditContext;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Removes the raw data of imports after the retention period (#1574): the source file, the reject file and the
 * rejected rows. The import with its counts, its allocations and the statistics stay.
 *
 * - The period counts from the later of the upload (`import.created_at`) and `counted_from`, the v1.0 release date:
 *   an import's raw data goes once both are more than `months` months ago.
 * - The switch `enabled` is off until the release candidate; without `counted_from` nothing is removed either.
 * - Before the rejected rows go, their classified reasons are stored with the import as counts, so the import
 *   quality page stays the same. Rows and counts change in one transaction; files are deleted after it.
 * - Imports with a pending or running run are left for the next pass; a pass takes at most `BATCH` imports.
 * - The pass records intent `import.raw_data.retention_deleted` with the number of imports, files and rejected rows;
 *   each import's entry of the pass shows when its raw data was removed.
 */
final readonly class ImportRawDataRetention
{
    public const string INTENT = 'import.raw_data.retention_deleted';

    public const string SKIP_DISABLED = 'disabled';
    public const string SKIP_NO_START_DATE = 'no_start_date';
    public const string SKIP_NOT_DUE = 'not_due';
    public const string SKIP_NOTHING_DUE = 'nothing_due';

    public const int BATCH = 200;

    /** @psalm-suppress PossiblyUnusedMethod Autowired. */
    public function __construct(
        private Connection $connection,
        private EntityManagerInterface $entityManager,
        private ImportQualityQuery $qualityQuery,
        private ImportRejectRepository $rejects,
        private ImportFileStorage $fileStorage,
        private AuditContext $auditContext,
        private ClockInterface $clock,
        #[Autowire(param: 'app.import.raw_data_retention.enabled')]
        private bool $enabled,
        #[Autowire(param: 'app.import.raw_data_retention.months')]
        private int $months,
        #[Autowire(param: 'app.import.raw_data_retention.counted_from')]
        private string $countedFrom,
    ) {
    }

    public function months(): int
    {
        return $this->months;
    }

    public function run(bool $dryRun = false): ImportRawDataRetentionResult
    {
        if (!$this->enabled) {
            return ImportRawDataRetentionResult::skipped(self::SKIP_DISABLED);
        }

        $start = '' === trim($this->countedFrom) ? false : \DateTimeImmutable::createFromFormat('!Y-m-d', trim($this->countedFrom), $this->clock->now()->getTimezone());
        if (false === $start) {
            return ImportRawDataRetentionResult::skipped(self::SKIP_NO_START_DATE);
        }

        $cutoff = $this->clock->now()->modify(\sprintf('-%d months', $this->months));
        if ($start >= $cutoff) {
            return ImportRawDataRetentionResult::skipped(self::SKIP_NOT_DUE);
        }

        /** @var list<int|string> $ids */
        $ids = $this->connection->fetchFirstColumn(
            'SELECT id FROM import WHERE created_at < :cutoff AND raw_data_removed_at IS NULL AND status NOT IN (:busy) ORDER BY id LIMIT '.self::BATCH,
            ['cutoff' => $cutoff->format('Y-m-d H:i:s'), 'busy' => [ImportStatus::PENDING->value, ImportStatus::RUNNING->value]],
            ['busy' => ArrayParameterType::STRING],
        );
        $importIds = array_map(intval(...), $ids);
        if ([] === $importIds) {
            return ImportRawDataRetentionResult::skipped(self::SKIP_NOTHING_DUE);
        }

        if ($dryRun) {
            return ImportRawDataRetentionResult::removed($importIds, 0, 0);
        }

        $now = $this->clock->now();
        /** @var array<int, list<string>> $files existing files per import */
        $files = [];
        $rejectRows = 0;
        $imports = [];
        foreach ($importIds as $importId) {
            $import = $this->entityManager->find(Import::class, $importId);
            if ($import instanceof Import) {
                $imports[$importId] = $import;
            }
        }

        $this->entityManager->wrapInTransaction(function () use ($imports, $now, &$files, &$rejectRows): void {
            foreach ($imports as $importId => $import) {
                $counts = $this->qualityQuery->reasonCountsOfImport($importId)->toArray();
                $rejectRows += $this->rejects->deleteByImport($import);
                $files[$importId] = array_values(array_filter(
                    [$import->getFilePath(), $import->getRejectFilePath()],
                    $this->fileStorage->exists(...),
                ));
                $import->markRawDataRemoved($now, $counts);
            }

            $this->auditContext->beginIntent(self::INTENT, [
                'months' => $this->months,
                'imports' => \count($imports),
                'files' => array_sum(array_map(\count(...), $files)),
                'reject_rows_deleted' => $rejectRows,
            ]);
            try {
                $this->entityManager->flush();
            } finally {
                $this->auditContext->endIntent();
            }
        });

        $filesDeleted = 0;
        foreach ($files as $importId => $paths) {
            foreach ($paths as $path) {
                $this->fileStorage->delete($path, self::INTENT, $importId);
                $filesDeleted += $this->fileStorage->exists($path) ? 0 : 1;
            }
        }

        return ImportRawDataRetentionResult::removed(array_keys($imports), $filesDeleted, $rejectRows);
    }
}
