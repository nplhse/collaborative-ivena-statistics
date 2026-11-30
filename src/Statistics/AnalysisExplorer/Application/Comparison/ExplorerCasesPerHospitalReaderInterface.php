<?php

declare(strict_types=1);

namespace App\Statistics\AnalysisExplorer\Application\Comparison;

use App\Statistics\AnalysisExplorer\Domain\AnalysisQuery;

/**
 * Cases per contributing hospital of one Analysis Explorer result: the input of the comparison rule and, per cell,
 * of the small-cell rule (#1859).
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

    /**
     * The same population per result cell (#1859): one entry per bucket, series and hospital, with the keys the
     * result rows use (series null without a column axis).
     *
     * @return list<array{bucket: string, series: ?string, hospitalId: int, cases: int}>
     */
    public function cells(AnalysisQuery $query): array;
}
