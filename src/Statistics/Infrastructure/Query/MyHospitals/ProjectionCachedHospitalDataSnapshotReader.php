<?php

declare(strict_types=1);

namespace App\Statistics\Infrastructure\Query\MyHospitals;

use App\Allocation\Application\Contracts\HospitalDataSnapshotReaderInterface;
use App\Allocation\Application\DTO\MyHospitals\HospitalDataSnapshot;
use App\Statistics\Infrastructure\Query\ProjectionResultCache;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * The data status for the time series of a statistics page (#3205), cached until the projection or an import changes.
 * A public view reads the status of every hospital with each request.
 *
 * My Hospitals keeps its own cache per hospital and reads {@see HospitalDataSnapshotQuery} directly.
 */
#[AsAlias(HospitalDataSnapshotReaderInterface::class, target: 'projection_cached')]
final readonly class ProjectionCachedHospitalDataSnapshotReader implements HospitalDataSnapshotReaderInterface
{
    public function __construct(
        private HospitalDataSnapshotQuery $query,
        private ProjectionResultCache $cache,
    ) {
    }

    /**
     * @param list<int> $hospitalIds
     *
     * @return array<int, HospitalDataSnapshot>
     */
    #[\Override]
    public function read(array $hospitalIds): array
    {
        return [] === $hospitalIds ? [] : $this->cache->get(
            'hospital_data_snapshots',
            [$hospitalIds],
            fn (): array => $this->query->read($hospitalIds),
            ['import'],
        );
    }
}
