<?php

declare(strict_types=1);

namespace App\Kpi\Infrastructure\HospitalDataRemoval;

use App\Kpi\Application\Service\KpiAggregationService;
use App\Shared\Application\HospitalDataRemoval\HospitalDataRemovalParticipantInterface;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * Recomputes the daily KPIs of every day the hospital had KPIs (#1539, ADR 052 section 9), after its imports went:
 * the hospital's own rows disappear and the platform-wide rows of those days no longer count its imports. Runs last.
 *
 * @psalm-suppress UnusedClass Tagged via HospitalDataRemovalParticipantInterface.
 */
#[AsTaggedItem(priority: -100)]
final readonly class KpiHospitalDataRemovalParticipant implements HospitalDataRemovalParticipantInterface
{
    /** @psalm-suppress PossiblyUnusedMethod Wired by the container. */
    public function __construct(
        private Connection $connection,
        private KpiAggregationService $aggregation,
    ) {
    }

    #[\Override]
    public function key(): string
    {
        return 'kpi';
    }

    #[\Override]
    public function countForHospital(int $hospitalId): array
    {
        return ['kpi_days' => (int) $this->connection->fetchOne('SELECT COUNT(*) FROM kpi_daily WHERE hospital_id = :hospital', ['hospital' => $hospitalId])];
    }

    #[\Override]
    public function removeForHospital(int $hospitalId): array
    {
        /** @var list<string> $dates */
        $dates = $this->connection->fetchFirstColumn('SELECT DISTINCT date FROM kpi_daily WHERE hospital_id = :hospital ORDER BY date', ['hospital' => $hospitalId]);
        foreach ($dates as $date) {
            $this->aggregation->aggregateForDate(new \DateTimeImmutable($date));
        }
        // A day without any import left keeps no row of the hospital either.
        $this->connection->executeStatement('DELETE FROM kpi_daily WHERE hospital_id = :hospital', ['hospital' => $hospitalId]);

        return ['recomputed_days' => \count($dates)];
    }
}
