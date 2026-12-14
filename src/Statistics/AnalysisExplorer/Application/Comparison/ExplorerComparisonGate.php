<?php

declare(strict_types=1);

namespace App\Statistics\AnalysisExplorer\Application\Comparison;

use App\Statistics\AnalysisExplorer\Domain\AnalysisQuery;
use App\Statistics\Application\CellSuppression\CellSuppressionViewer;
use App\Statistics\Application\ComparisonPrivacyRule;
use App\User\Domain\Entity\User;

/**
 * Applies {@see ComparisonPrivacyRule} to one Analysis Explorer result (#1859): the live explorer, saved and public
 * views and the CSV export. Administrators are exempt; the viewer's own hospitals are those with the Statistics
 * permission.
 */
final readonly class ExplorerComparisonGate
{
    public function __construct(
        private ExplorerCasesPerHospitalReaderInterface $casesPerHospital,
        private CellSuppressionViewer $viewer,
    ) {
    }

    public function isWithheld(AnalysisQuery $query, ?User $user): bool
    {
        $own = $this->viewer->ownHospitalIds($user);

        return null !== $own && !ComparisonPrivacyRule::isShown($this->casesPerHospital->casesByHospital($query), $own);
    }
}
