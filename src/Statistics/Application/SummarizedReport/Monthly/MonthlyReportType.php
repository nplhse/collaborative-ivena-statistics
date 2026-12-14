<?php

declare(strict_types=1);

namespace App\Statistics\Application\SummarizedReport\Monthly;

use App\Statistics\Application\CellSuppression\CellSuppressionContext;
use App\Statistics\Application\CellSuppression\CellSuppressionViewer;
use App\Statistics\Application\ComparisonPrivacyGate;
use App\Statistics\Application\DTO\StatisticsContext;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\SummarizedReport\ReportBuildResult;
use App\Statistics\Application\SummarizedReport\ReportTypeInterface;

final readonly class MonthlyReportType implements ReportTypeInterface
{
    public function __construct(
        private MonthlyReportBuilder $monthlyReportBuilder,
        private ComparisonPrivacyGate $comparisonPrivacyGate,
        private CellSuppressionViewer $cellSuppressionViewer,
    ) {
    }

    #[\Override]
    public function key(): string
    {
        return 'monthly';
    }

    #[\Override]
    public function labelTranslationKey(): string
    {
        return 'stats.reports.types.monthly.label';
    }

    #[\Override]
    public function descriptionTranslationKey(): string
    {
        return 'stats.reports.types.monthly.description';
    }

    #[\Override]
    public function supports(StatisticsFilter $filter): bool
    {
        return true;
    }

    #[\Override]
    public function build(StatisticsContext $context, string $locale, array $options = []): ReportBuildResult
    {
        [$year, $month] = $this->yearAndMonth($options);
        $withheld = $this->isComparisonWithheld($context, $options);

        return new ReportBuildResult(
            '@Statistics/reports/types/monthly.html.twig',
            $this->monthlyReportBuilder->build(
                $context,
                $locale,
                year: $year,
                month: $month,
                // #1858: small cells are hidden from restricted viewers.
                cells: $withheld ? CellSuppressionContext::none() : $this->cellSuppressionViewer->context($context->user),
            ),
            $withheld,
        );
    }

    #[\Override]
    public function isComparisonWithheld(StatisticsContext $context, array $options = []): bool
    {
        [$year, $month] = $this->yearAndMonth($options);
        $population = $this->monthlyReportBuilder->population($context, year: $year, month: $month);

        return $this->comparisonPrivacyGate->isWithheld($context->user, $population->scope, $population->period, $population->drawer);
    }

    /**
     * @param array<string, scalar|null> $options
     *
     * @return array{?int, ?int}
     */
    private function yearAndMonth(array $options): array
    {
        $year = isset($options['year']) ? filter_var($options['year'], FILTER_VALIDATE_INT) : null;
        $month = isset($options['month']) ? filter_var($options['month'], FILTER_VALIDATE_INT) : null;

        return [false !== $year ? $year : null, false !== $month ? $month : null];
    }
}
