<?php

declare(strict_types=1);

namespace App\Import\Infrastructure\HospitalDataRemoval;

use App\Import\Application\HospitalDataRemoval\HospitalImportDeleter;
use App\Shared\Application\HospitalDataRemoval\HospitalDataRemovalParticipantInterface;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * Deletes every remaining import of the hospital (#1539): allocation and closure imports with their allocations, MCI
 * cases, closures, projection rows, rejects and source files. Encounter imports went before (Encounter participant),
 * so that encounters are removed in the order the key change uses.
 *
 * @psalm-suppress UnusedClass Tagged via HospitalDataRemovalParticipantInterface.
 */
#[AsTaggedItem(priority: 100)]
final readonly class ImportHospitalDataRemovalParticipant implements HospitalDataRemovalParticipantInterface
{
    /** @psalm-suppress PossiblyUnusedMethod Wired by the container. */
    public function __construct(
        private Connection $connection,
        private HospitalImportDeleter $deleter,
    ) {
    }

    #[\Override]
    public function key(): string
    {
        return 'imports';
    }

    #[\Override]
    public function countForHospital(int $hospitalId): array
    {
        return [
            'imports' => $this->count('import', $hospitalId),
            'allocations' => $this->count('allocation', $hospitalId),
            'mci_cases' => $this->count('mci_case', $hospitalId),
            'closures' => $this->count('closure_interval', $hospitalId),
        ];
    }

    #[\Override]
    public function removeForHospital(int $hospitalId): array
    {
        /** @var list<int|string> $importIds */
        $importIds = $this->connection->fetchFirstColumn('SELECT id FROM import WHERE hospital_id = :hospital ORDER BY id', ['hospital' => $hospitalId]);

        return ['imports' => $this->deleter->delete($hospitalId, array_map(intval(...), $importIds))];
    }

    private function count(string $table, int $hospitalId): int
    {
        return (int) $this->connection->fetchOne(\sprintf('SELECT COUNT(*) FROM %s WHERE hospital_id = :hospital', $table), ['hospital' => $hospitalId]);
    }
}
