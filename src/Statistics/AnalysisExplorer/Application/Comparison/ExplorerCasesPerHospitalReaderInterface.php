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
     * reference comparison. An allocation counts once, also when it falls into several buckets (clinical indicator
     * axes, #2905). The hospitals data source counts every hospital of the population once.
     *
     * @return array<int, int> hospital id => cases
     */
    public function casesByHospital(AnalysisQuery $query): array;

    /**
     * The result's cases per hospital in its scope and in all assignments, with the same population otherwise, read in
     * one statement (ADR 058, #2836), each allocation counted once as in {@see self::casesByHospital()}. Only for the
     * allocations data source.
     *
     * @return array<int, array{scope: int, all: int}> hospital id => cases, only hospitals with cases in all assignments
     */
    public function casesByHospitalWithAllAssignments(AnalysisQuery $query): array;

    /**
     * The same population per result cell (#1859): one entry per bucket, series and hospital, with the keys the
     * result rows use (series null without a column axis).
     *
     * @return list<array{bucket: string, series: ?string, hospitalId: int, cases: int}>
     */
    public function cells(AnalysisQuery $query): array;

    /**
     * The data basis per hospital (ADR 059): `total` is the population before the missing-value handling, `included`
     * the evaluated allocations, `all` the total in all assignments, read in the same statement when it is asked for
     * and equal to the total otherwise. Only for the allocations data source.
     *
     * @return array<int, array{total: int, included: int, all: int}> hospital id => counts
     */
    public function dataBasis(AnalysisQuery $query, bool $withAllAssignments): array;
}
