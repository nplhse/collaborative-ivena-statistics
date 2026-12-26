<?php

declare(strict_types=1);

namespace App\Import\Infrastructure\Retention;

use App\Import\Application\Retention\RawDataRetentionPeriod;
use App\Import\Application\Service\ImportFileSharing;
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
 * - An import's raw data goes once its upload (`import.created_at`) is longer ago than `retention_period`, and
 *   only while `auto_purge` is on; it is off until v1.0.
 * - Before the rejected rows go, their classified reasons are stored with the import as counts, so the import
 *   quality page stays the same. Rows and counts change in one transaction; files are deleted after it.
 * - A source file that an import with raw data still uses (same content, #2648) stays; it goes with the last of them.
 * - Imports with a pending or running run are left for the next pass; a pass takes at most `BATCH` imports.
 * - The pass records intent `import.raw_data.retention_deleted` with the number of imports, files and rejected rows;
 *   each import's entry of the pass shows when its raw data was removed.
 */
final readonly class ImportRawDataRetention
{
    public const string INTENT = 'import.raw_data.retention_deleted';

    public const string SKIP_DISABLED = 'disabled';
    public const string SKIP_NOTHING_DUE = 'nothing_due';

    public const int BATCH = 200;

    public function __construct(
        private Connection $connection,
        private EntityManagerInterface $entityManager,
        private ImportQualityQuery $qualityQuery,
        private ImportRejectRepository $rejects,
        private ImportFileStorage $fileStorage,
        private ImportFileSharing $fileSharing,
        private AuditContext $auditContext,
        private ClockInterface $clock,
        #[Autowire(param: 'app.import.raw_data_retention.auto_purge')]
        private bool $autoPurge,
        #[Autowire(param: 'app.import.raw_data_retention.retention_period')]
        private string $retentionPeriod,
    ) {
    }

    public function period(): RawDataRetentionPeriod
    {
        return RawDataRetentionPeriod::fromString($this->retentionPeriod);
    }

    public function run(bool $dryRun = false): ImportRawDataRetentionResult
    {
        if (!$this->autoPurge) {
            return ImportRawDataRetentionResult::skipped(self::SKIP_DISABLED);
        }

        $cutoff = $this->period()->cutoff($this->clock->now());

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

        $passIds = array_keys($imports);
        /** @var array<string, true> $listed */
        $listed = [];
        $deletable = function (?string $path) use (&$listed): bool {
            if (null === $path || isset($listed[$path]) || !$this->fileStorage->exists($path)) {
                return false;
            }
            $listed[$path] = true;

            return true;
        };

        $filesDeleted = 0;
        $this->fileSharing->whileLocked(function () use ($imports, $passIds, $now, $deletable, &$files, &$rejectRows, &$filesDeleted): void {
            $this->entityManager->wrapInTransaction(function () use ($imports, $passIds, $now, $deletable, &$files, &$rejectRows): void {
                foreach ($imports as $importId => $import) {
                    $counts = $this->qualityQuery->reasonCountsOfImport($importId)->toArray();
                    $rejectRows += $this->rejects->deleteByImport($import);
                    // A source file that an import outside the pass still uses stays; one the pass shares is listed once.
                    $source = $import->getFilePath();
                    $keepSource = $this->fileSharing->isUsedByOthers($source, $importId, ...$passIds);
                    $files[$importId] = array_values(array_filter(
                        [$keepSource ? null : $source, $import->getRejectFilePath()],
                        $deletable,
                    ));
                    $import->markRawDataRemoved($now, $counts);
                }

                $this->auditContext->beginIntent(self::INTENT, [
                    'retention_period' => $this->period()->toString(),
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

            foreach ($files as $importId => $paths) {
                foreach ($paths as $path) {
                    $this->fileStorage->delete($path, self::INTENT, $importId);
                    $filesDeleted += $this->fileStorage->exists($path) ? 0 : 1;
                }
            }
        });

        return ImportRawDataRetentionResult::removed(array_keys($imports), $filesDeleted, $rejectRows);
    }
}
