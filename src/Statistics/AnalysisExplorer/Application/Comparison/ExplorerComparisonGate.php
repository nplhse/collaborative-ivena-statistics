<?php

declare(strict_types=1);

namespace App\Statistics\AnalysisExplorer\Application\Comparison;

use App\Statistics\AnalysisExplorer\Domain\AnalysisQuery;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDataSourceKey;
use App\Statistics\Application\CellSuppression\CellSuppressionViewer;
use App\Statistics\Application\ComparisonPrivacyRule;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\User\Domain\Entity\User;
use Psr\Log\LoggerInterface;

/**
 * Applies {@see ComparisonPrivacyRule} to one Analysis Explorer result (#1859): the live explorer, saved and public
 * views and the CSV export. Administrators are exempt; the viewer's own hospitals are those with the Statistics
 * permission. For the allocations data source a scope other than all assignments is also checked by its remainder
 * against all assignments (ADR 058, #2836).
 */
final readonly class ExplorerComparisonGate
{
    public function __construct(
        private ExplorerCasesPerHospitalReaderInterface $casesPerHospital,
        private CellSuppressionViewer $viewer,
        private LoggerInterface $logger,
    ) {
    }

    public function isWithheld(AnalysisQuery $query, ?User $user): bool
    {
        $own = $this->viewer->ownHospitalIds($user);
        if (null === $own) {
            return false;
        }

        if (AnalysisDataSourceKey::Allocations !== $query->dataSourceKey || $this->isAllAssignments($query->scopeCriteria)) {
            return !ComparisonPrivacyRule::isShown($this->casesPerHospital->casesByHospital($query), $own);
        }

        $shown = ComparisonPrivacyRule::isShownWithRemainder($this->casesPerHospital->casesByHospitalWithAllAssignments($query), $own);
        if (null === $shown) {
            $this->logger->warning('Explorer remainder check found a hospital with more cases in the scope than in all assignments; the result is withheld.', [
                'from' => $query->periodBounds->from?->format(\DATE_ATOM),
                'to_exclusive' => $query->periodBounds->toExclusive?->format(\DATE_ATOM),
            ]);

            return true;
        }

        return !$shown;
    }

    private function isAllAssignments(StatisticsScopeCriteria $scope): bool
    {
        return null === $scope->hospitalIds
            && null === $scope->dispatchAreaId
            && null === $scope->locationCodes
            && null === $scope->tierCodes;
    }
}
