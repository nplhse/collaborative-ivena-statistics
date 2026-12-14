<?php

declare(strict_types=1);

namespace App\Statistics\Application;

use App\Shared\Infrastructure\Monitoring\Metrics\MetricCatalog;
use App\Shared\Infrastructure\Monitoring\Metrics\OperationalMetrics;
use App\Statistics\Application\Contract\CasesPerHospitalReaderInterface;
use App\Statistics\Application\Contract\HospitalAccessInterface;
use App\Statistics\Application\DTO\StatisticsDrawerFilter;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\Application\Insights\InsightPopulationFilter;
use App\User\Domain\Entity\User;

/**
 * Applies {@see ComparisonPrivacyRule} to one statistics result of the current viewer (#1857). Administrators are
 * exempt; the viewer's own hospitals are those with the Statistics permission. Pages pass the same scope, period,
 * drawer and population as their own queries and render the placeholder state when the result is withheld.
 */
final class ComparisonPrivacyGate
{
    /** @var array<string, bool> */
    private array $memo = [];

    public function __construct(
        private readonly CasesPerHospitalReaderInterface $casesPerHospitalQuery,
        private readonly HospitalAccessInterface $hospitalAccess,
        private readonly ?OperationalMetrics $metrics = null,
    ) {
    }

    public function isWithheld(
        ?User $viewer,
        StatisticsScopeCriteria $scope,
        StatisticsPeriodBounds $period,
        ?StatisticsDrawerFilter $drawer = null,
        ?InsightPopulationFilter $population = null,
        ?string $requiredColumn = null,
    ): bool {
        if ($viewer instanceof User && $this->hospitalAccess->isAdminHospitalScopeUser($viewer)) {
            return false;
        }

        $ownHospitalIds = $viewer instanceof User ? $this->hospitalAccess->accessibleHospitalIds($viewer) : [];
        $key = serialize([$ownHospitalIds, $scope, $period, $drawer, $population, $requiredColumn]);

        if (!\array_key_exists($key, $this->memo)) {
            $this->memo[$key] = !ComparisonPrivacyRule::isShown(
                $this->casesPerHospitalQuery->fetch($scope, $period, $drawer, $population, $requiredColumn),
                $ownHospitalIds,
            );
            // How often the comparison rule withholds a result (#974); once per distinct check, not per call.
            $this->metrics?->count(MetricCatalog::STATISTICS_COMPARISON_RULE, ['result' => $this->memo[$key] ? 'withheld' : 'shown']);
        }

        return $this->memo[$key];
    }
}
