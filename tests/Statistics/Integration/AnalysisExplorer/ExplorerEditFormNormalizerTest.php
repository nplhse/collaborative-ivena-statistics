<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\AnalysisExplorer;

use App\Statistics\AnalysisExplorer\Application\ExplorerEditFormNormalizer;
use App\Statistics\AnalysisExplorer\UI\Form\Data\ExplorerEditFormData;
use App\Statistics\UI\Form\Data\StatisticsScopePeriodFormData;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class ExplorerEditFormNormalizerTest extends KernelTestCase
{
    private ExplorerEditFormNormalizer $normalizer;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->normalizer = self::getContainer()->get(ExplorerEditFormNormalizer::class);
    }

    public function testGenderRowsWithEmptyGrainDefaultsToTotal(): void
    {
        $normalized = $this->normalizer->normalize($this->formData(
            rowDimension: 'gender',
            rowGrain: null,
            chartType: 'bar',
        ));

        self::assertSame('gender', $normalized->rowDimension);
        self::assertSame('total', $normalized->rowGrain);
        self::assertNull($normalized->columnDimension);
    }

    public function testTimeRowsWithGenderColumnsFallsBackFromBarToGroupedBar(): void
    {
        $normalized = $this->normalizer->normalize($this->formData(
            rowDimension: 'time',
            rowGrain: 'month',
            chartType: 'bar',
            columnDimension: 'gender',
            columnGrain: 'total',
        ));

        self::assertSame('time', $normalized->rowDimension);
        self::assertSame('gender', $normalized->columnDimension);
        self::assertSame('grouped_bar', $normalized->chartType);
    }

    public function testTimeRowsKeepsTotalGrain(): void
    {
        $normalized = $this->normalizer->normalize($this->formData(
            rowDimension: 'time',
            rowGrain: 'total',
            chartType: 'bar',
        ));

        self::assertSame('time', $normalized->rowDimension);
        self::assertSame('total', $normalized->rowGrain);
    }

    public function testHospitalRowOnPublicScopeDowngradesToTime(): void
    {
        $normalized = $this->normalizer->normalize($this->formData(
            rowDimension: 'hospital',
            rowGrain: 'total',
            chartType: 'bar',
        ));

        self::assertSame('time', $normalized->rowDimension);
        self::assertSame('calendar_month', $normalized->rowGrain);
    }

    public function testTimeRowsWithUrgencyColumnsKeepsStackedBarChartType(): void
    {
        $normalized = $this->normalizer->normalize($this->formData(
            rowDimension: 'time',
            rowGrain: 'year',
            chartType: 'stacked_bar',
            columnDimension: 'urgency',
            columnGrain: 'total',
        ));

        self::assertSame('time', $normalized->rowDimension);
        self::assertSame('year', $normalized->rowGrain);
        self::assertSame('urgency', $normalized->columnDimension);
        self::assertSame('stacked_bar', $normalized->chartType);
    }

    public function testDistributionProfileKeepsColumnAxis(): void
    {
        $normalized = $this->normalizer->normalize(new ExplorerEditFormData(
            scopePeriod: new StatisticsScopePeriodFormData('public', null, 'last_12_months'),
            dataSource: 'allocations',
            rowDimension: 'urgency',
            rowGrain: 'total',
            columnDimension: 'gender',
            columnGrain: 'total',
            metric: 'transport_time_distribution',
            chartType: 'box_plot',
        ));

        self::assertSame('urgency', $normalized->rowDimension);
        self::assertSame('gender', $normalized->columnDimension);
        self::assertSame('transport_time_distribution', $normalized->metric);
        self::assertSame('box_plot', $normalized->chartType);
        self::assertSame('flat', $normalized->tableLayout);
    }

    public function testTimeRowsWithGenderColumnsForceColumnGrainTotal(): void
    {
        $normalized = $this->normalizer->normalize($this->formData(
            rowDimension: 'time',
            rowGrain: 'month',
            chartType: 'grouped_bar',
            columnDimension: 'gender',
            columnGrain: 'month',
        ));

        self::assertSame('gender', $normalized->columnDimension);
        self::assertSame('total', $normalized->columnGrain);
    }

    public function testDepartmentRowsWithTimeColumnsDefaultColumnGrainToMonth(): void
    {
        $normalized = $this->normalizer->normalize($this->formData(
            rowDimension: 'department',
            rowGrain: 'total',
            chartType: 'grouped_bar',
            columnDimension: 'time',
            columnGrain: null,
        ));

        self::assertSame('time', $normalized->columnDimension);
        self::assertSame('calendar_month', $normalized->columnGrain);
    }

    public function testDepartmentRowsWithTimeColumnsKeepValidSubmittedYearGrain(): void
    {
        $normalized = $this->normalizer->normalize($this->formData(
            rowDimension: 'department',
            rowGrain: 'total',
            chartType: 'grouped_bar',
            columnDimension: 'time',
            columnGrain: 'year',
        ));

        self::assertSame('year', $normalized->columnGrain);
    }

    public function testTimeColumnsKeepAllAllocationsGrain(): void
    {
        $normalized = $this->normalizer->normalize($this->formData(
            rowDimension: 'department',
            rowGrain: 'total',
            chartType: 'grouped_bar',
            columnDimension: 'time',
            columnGrain: 'total',
        ));

        self::assertSame('total', $normalized->columnGrain);
    }

    public function testChangingRowGrainDoesNotAffectBreakdownColumnGrain(): void
    {
        $normalized = $this->normalizer->normalize($this->formData(
            rowDimension: 'time',
            rowGrain: 'year',
            chartType: 'grouped_bar',
            columnDimension: 'urgency',
            columnGrain: 'year',
        ));

        self::assertSame('total', $normalized->columnGrain);
    }

    public function testMetricsAsRowsFallsBackToMatrixWithoutAdditionalMetrics(): void
    {
        $normalized = $this->normalizer->normalize(new ExplorerEditFormData(
            scopePeriod: new StatisticsScopePeriodFormData('public', null, 'last_12_months'),
            rowDimension: 'age_group',
            rowGrain: 'total',
            columnDimension: 'urgency',
            columnGrain: 'total',
            metric: 'allocation_count',
            chartType: 'bar',
            tableLayout: 'matrix_metrics_as_rows',
        ));

        self::assertSame('matrix', $normalized->tableLayout);
    }

    public function testMetricsAsRowsStaysWhenAdditionalMetricsAreSelected(): void
    {
        $normalized = $this->normalizer->normalize(new ExplorerEditFormData(
            scopePeriod: new StatisticsScopePeriodFormData('public', null, 'last_12_months'),
            dataSource: 'hospitals',
            rowDimension: 'hospital_tier',
            rowGrain: 'total',
            columnDimension: 'hospital_location',
            columnGrain: 'total',
            metric: 'hospital_count',
            chartType: 'bar',
            tableLayout: 'matrix_metrics_as_rows',
            additionalTableMetrics: ['sum_beds'],
        ));

        self::assertSame('matrix_metrics_as_rows', $normalized->tableLayout);
        self::assertSame(['sum_beds'], $normalized->additionalTableMetrics);
    }

    public function testNormalizePreservesFilterFields(): void
    {
        $normalized = $this->normalizer->normalize(new ExplorerEditFormData(
            scopePeriod: new StatisticsScopePeriodFormData('public', null, 'last_12_months'),
            rowDimension: 'time',
            rowGrain: 'month',
            metric: 'allocation_count',
            chartType: 'bar',
            filterUrgency: 2,
            filterIndicationId: 15,
            filterIndicationGroupId: 3,
        ));

        self::assertSame(2, $normalized->filterUrgency);
        self::assertSame(15, $normalized->filterIndicationId);
        self::assertSame(3, $normalized->filterIndicationGroupId);
    }

    public function testHospitalColumnClearsComparePopulation(): void
    {
        $normalized = $this->normalizer->normalize(new ExplorerEditFormData(
            scopePeriod: new StatisticsScopePeriodFormData('public', null, 'last_12_months'),
            dataSource: 'hospitals',
            rowDimension: 'hospital_tier',
            rowGrain: 'total',
            columnDimension: 'hospital_location',
            columnGrain: 'total',
            metric: 'hospital_count',
            chartType: 'grouped_bar',
            hospitalPopulation: 'compare',
        ));

        self::assertSame('hospital_location', $normalized->columnDimension);
        self::assertSame('participating', $normalized->hospitalPopulation);
    }

    public function testHospitalCompareStaysWhenPopulationGroupIsAnAxis(): void
    {
        $normalized = $this->normalizer->normalize(new ExplorerEditFormData(
            scopePeriod: new StatisticsScopePeriodFormData('public', null, 'last_12_months'),
            dataSource: 'hospitals',
            rowDimension: 'hospital_population_group',
            rowGrain: 'total',
            columnDimension: 'hospital_tier',
            columnGrain: 'total',
            metric: 'hospital_count',
            chartType: 'grouped_bar',
            hospitalPopulation: 'compare',
        ));

        self::assertSame('compare', $normalized->hospitalPopulation);
    }

    public function testHospitalCompareStaysWithoutAColumn(): void
    {
        $normalized = $this->normalizer->normalize(new ExplorerEditFormData(
            scopePeriod: new StatisticsScopePeriodFormData('public', null, 'last_12_months'),
            dataSource: 'hospitals',
            rowDimension: 'hospital_tier',
            rowGrain: 'total',
            metric: 'hospital_count',
            chartType: 'grouped_bar',
            hospitalPopulation: 'compare',
        ));

        self::assertNull($normalized->columnDimension);
        self::assertSame('compare', $normalized->hospitalPopulation);
    }

    public function testHospitalCompareStaysWhenPopulationGroupIsTheColumn(): void
    {
        $normalized = $this->normalizer->normalize(new ExplorerEditFormData(
            scopePeriod: new StatisticsScopePeriodFormData('public', null, 'last_12_months'),
            dataSource: 'hospitals',
            rowDimension: 'hospital_tier',
            rowGrain: 'total',
            columnDimension: 'hospital_population_group',
            columnGrain: 'total',
            metric: 'hospital_count',
            chartType: 'grouped_bar',
            hospitalPopulation: 'compare',
        ));

        self::assertSame('compare', $normalized->hospitalPopulation);
    }

    private function formData(
        string $rowDimension,
        ?string $rowGrain,
        string $chartType,
        ?string $columnDimension = null,
        ?string $columnGrain = null,
    ): ExplorerEditFormData {
        return new ExplorerEditFormData(
            scopePeriod: new StatisticsScopePeriodFormData('public', null, 'last_12_months'),
            rowDimension: $rowDimension,
            rowGrain: $rowGrain,
            columnDimension: $columnDimension,
            columnGrain: $columnGrain,
            metric: 'allocation_count',
            chartType: $chartType,
        );
    }
}
