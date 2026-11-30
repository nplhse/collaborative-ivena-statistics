<?php

declare(strict_types=1);

namespace App\Statistics\AnalysisExplorer\Application\Comparison;

use App\Statistics\AnalysisExplorer\Domain\AnalysisQuery;

/**
 * Cases per contributing hospital of one Analysis Explorer result, the input of the comparison rule (#1859).
 */
interface ExplorerCasesPerHospitalReaderInterface
{
    /**
     * The result's population after scope, period, analysis filters, the axes' missing-value handling and the
     * reference comparison. The hospitals data source counts every hospital of the population once.
     *
     * @return array<int, int> hospital id => cases
     */
    public function casesByHospital(AnalysisQuery $query): array;
}
