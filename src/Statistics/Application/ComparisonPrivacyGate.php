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
use Psr\Log\LoggerInterface;

/**
 * Applies {@see ComparisonPrivacyRule} to one statistics result of the current viewer (#1857). Administrators are
 * exempt; the viewer's own hospitals are those with the Statistics permission. Pages pass the same scope, period,
 * drawer and population as their own queries and render the placeholder state when the result is withheld.
 *
 * A result in a narrower scope is also withheld when the remainder "all assignments minus the scope" fails the rule
 * (ADR 058), so that subtracting two shown results cannot disclose a population the rule would not show.
 */
final class ComparisonPrivacyGate
{
    /** @var array<string, bool> */
    private array $memo = [];

    public function __construct(
        private readonly CasesPerHospitalReaderInterface $casesPerHospitalQuery,
        private readonly HospitalAccessInterface $hospitalAccess,
        private readonly LoggerInterface $logger,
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
            $this->memo[$key] = $this->isAllAssignments($scope)
                ? !ComparisonPrivacyRule::isShown($this->casesPerHospitalQuery->fetch($scope, $period, $drawer, $population, $requiredColumn), $ownHospitalIds)
                : $this->isWithheldWithRemainder($scope, $period, $drawer, $population, $requiredColumn, $ownHospitalIds);
            // How often the comparison rule withholds a result (#974); once per distinct check, not per call.
            $this->metrics?->count(MetricCatalog::STATISTICS_COMPARISON_RULE, ['result' => $this->memo[$key] ? 'withheld' : 'shown']);
        }

        return $this->memo[$key];
    }

    /**
     * @param list<int> $ownHospitalIds
     */
    private function isWithheldWithRemainder(
        StatisticsScopeCriteria $scope,
        StatisticsPeriodBounds $period,
        ?StatisticsDrawerFilter $drawer,
        ?InsightPopulationFilter $population,
        ?string $requiredColumn,
        array $ownHospitalIds,
    ): bool {
        $cases = $this->casesPerHospitalQuery->fetchWithAllAssignments($scope, $period, $drawer, $population, $requiredColumn);
        $inScope = array_map(static fn (array $counts): int => $counts['scope'], $cases);

        if (!ComparisonPrivacyRule::isShown($inScope, $ownHospitalIds)) {
            return true;
        }

        // Only own hospitals contribute: the remainder holds the same foreign hospitals as all assignments, which is
        // checked as a result of its own, so the check would add nothing but could withhold the viewer's own data.
        if ([] === array_diff_key(array_filter($inScope), array_flip($ownHospitalIds))) {
            return false;
        }

        $remainder = [];
        foreach ($cases as $hospitalId => $counts) {
            $remainder[$hospitalId] = $counts['all'] - $counts['scope'];
        }

        if ([] !== array_filter($remainder, static fn (int $count): bool => $count < 0)) {
            $this->logger->warning('Comparison remainder check found a hospital with more cases in the scope than in all assignments; the result is withheld.', [
                'from' => $period->from?->format(\DATE_ATOM),
                'to_exclusive' => $period->toExclusive?->format(\DATE_ATOM),
            ]);

            return true;
        }

        return !ComparisonPrivacyRule::isShown($remainder, $ownHospitalIds);
    }

    private function isAllAssignments(StatisticsScopeCriteria $scope): bool
    {
        return null === $scope->hospitalIds && null === $scope->dispatchAreaId
            && null === $scope->locationCodes && null === $scope->tierCodes;
    }
}
