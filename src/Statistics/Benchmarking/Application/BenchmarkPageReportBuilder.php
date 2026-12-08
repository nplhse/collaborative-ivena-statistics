<?php

declare(strict_types=1);

namespace App\Statistics\Benchmarking\Application;

use App\Allocation\Domain\Enum\HospitalPermission;
use App\Statistics\Application\CellSuppression\CellSuppressionContext;
use App\Statistics\Application\CellSuppression\CellSuppressionViewer;
use App\Statistics\Application\ComparisonPrivacyGate;
use App\Statistics\Application\ComparisonScopeResolver;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\StatisticsContextFactory;
use App\Statistics\Application\StatisticsDrawerFilterFactory;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkPageReport;
use App\User\Domain\Entity\User;
use Symfony\Component\HttpFoundation\Request;

/**
 * Builds the report of the benchmarking page from its request (#2327). The page and the cache warmer use the same
 * steps, so a warmed entry has exactly the key the page looks up.
 */
final readonly class BenchmarkPageReportBuilder
{
    public function __construct(
        private BenchmarkReportService $benchmarkReportService,
        private BenchmarkCriteriaFactory $benchmarkCriteriaFactory,
        private ComparisonScopeResolver $comparisonScopeResolver,
        private StatisticsContextFactory $statisticsContextFactory,
        private ComparisonPrivacyGate $comparisonPrivacyGate,
        private StatisticsDrawerFilterFactory $drawerFilterFactory,
        private CellSuppressionViewer $cellSuppressionViewer,
    ) {
    }

    public function build(Request $request, ?User $user, StatisticsFilter $filter): BenchmarkPageReport
    {
        $comparisonFilter = $this->comparisonScopeResolver->resolve($request, $user, $filter, HospitalPermission::Benchmarking);
        $context = $this->statisticsContextFactory->create(
            $user,
            $filter,
            comparisonFilter: $comparisonFilter,
            // #1041: the drawer applies to both sides alike.
            drawerFilter: $this->drawerFilterFactory->fromRequest($request),
        );
        $criteria = $this->benchmarkCriteriaFactory->create($context, $comparisonFilter);
        // #1857: each side must pass the comparison rule, otherwise the whole comparison is withheld. The rule is
        // checked on the cases the drawer keeps (#1041), so a filter cannot reveal a single hospital.
        $comparisonWithheld = $this->comparisonPrivacyGate->isWithheld($user, $criteria->primaryScope, $criteria->primaryPeriod, $context->drawerFilter)
            || $this->comparisonPrivacyGate->isWithheld($user, $criteria->comparisonScope, $criteria->comparisonPeriod, $context->drawerFilter);
        // #1858: small cells of each side are hidden from restricted viewers.
        $cells = $comparisonWithheld ? CellSuppressionContext::none() : $this->cellSuppressionViewer->context($user);
        $report = $this->benchmarkReportService->build($criteria, $context->drawerFilter, $cells);

        return new BenchmarkPageReport($comparisonFilter, $criteria, $context->drawerFilter, $cells, $comparisonWithheld, $report);
    }
}
