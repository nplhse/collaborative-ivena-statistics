<?php

declare(strict_types=1);

namespace App\Statistics\Infrastructure\HospitalDataRemoval;

use App\Shared\Application\HospitalDataRemoval\HospitalDataRemovalParticipantInterface;
use App\Statistics\Application\Contract\OverviewMaterializedViewsInterface;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeBurdenCache;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * Removes the derived statistics of a hospital (#1539, ADR 052 section 9) after its imports and allocations went:
 * projection rows and closure analysis and volume rows that are keyed by the hospital (`closure_volume_hour` is a view
 * over the two volume tables). The closure rebuilds the import deletions queued stay: they recompute what depends on
 * the removed rows and find nothing left for the hospital itself. Then the overview
 * materialized views are refreshed (or deferred) and the closure volume cache is cleared, so no number of the
 * hospital is served any more. Comparison groups recompute from what is left; a group that falls below the minimum
 * of three hospitals is hidden by the existing rules.
 */
#[AsTaggedItem(priority: 0)]
final readonly class StatisticsHospitalDataRemovalParticipant implements HospitalDataRemovalParticipantInterface
{
    /** Tables keyed by hospital, in the order they are deleted. */
    private const array TABLES = [
        'projection_rows' => 'allocation_stats_projection',
        'closure_relation_candidates' => 'closure_relation_candidate',
        'closure_events' => 'closure_event',
        'closure_analysis_intervals' => 'closure_analysis_interval',
    ];

    public function __construct(
        private Connection $connection,
        private OverviewMaterializedViewsInterface $materializedViews,
        private ClosureVolumeBurdenCache $closureVolumeCache,
    ) {
    }

    #[\Override]
    public function key(): string
    {
        return 'statistics';
    }

    #[\Override]
    public function label(): TranslatableInterface
    {
        return new TranslatableMessage('hospital_data_removal.step.statistics', [], 'allocation');
    }

    #[\Override]
    public function countForHospital(int $hospitalId): array
    {
        return [];
    }

    #[\Override]
    public function removeForHospital(int $hospitalId): array
    {
        $removed = [];
        foreach (self::TABLES as $item => $table) {
            $removed[$item] = (int) $this->connection->executeStatement(\sprintf('DELETE FROM %s WHERE hospital_id = :hospital', $table), ['hospital' => $hospitalId]);
        }
        // The hours carry no hospital of their own; they are deleted first, because deleting their population would
        // remove them uncounted (ON DELETE CASCADE).
        $removed['closure_volume_population_hours'] = (int) $this->connection->executeStatement(
            'DELETE FROM closure_volume_population_hour h USING closure_volume_population p WHERE p.id = h.population_id AND p.hospital_id = :hospital',
            ['hospital' => $hospitalId],
        );
        $this->connection->executeStatement('DELETE FROM closure_volume_population WHERE hospital_id = :hospital', ['hospital' => $hospitalId]);

        $this->materializedViews->refreshOrDefer('hospital_data_removed');
        $this->closureVolumeCache->clear();

        return $removed;
    }
}
