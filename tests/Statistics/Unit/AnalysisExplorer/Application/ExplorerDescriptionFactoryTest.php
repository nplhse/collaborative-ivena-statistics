<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\AnalysisExplorer\Application;

use App\Statistics\AnalysisExplorer\Application\ExplorerDescriptionFactory;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisAxisRef;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDataSourceKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDimensionGrain;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDimensionKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisMetricKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\ChartPresentationType;
use App\Tests\Statistics\Support\ExplorerDimensionLabelTestSupport;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

final class ExplorerDescriptionFactoryTest extends TestCase
{
    use ExplorerDimensionLabelTestSupport;

    public function testDescriptionForGenderTotal(): void
    {
        $factory = $this->factory([
            'stats.analysis_explorer.description.breakdown_total' => 'Allocation counts grouped by {dimension}.',
            'stats.analysis_explorer.allocations_by_dimension' => 'Allocations by {dimension}',
            'stats.analysis_explorer.dimension.gender' => 'Gender',
            'stats.analysis_explorer.dimension_inline.gender' => 'gender',
        ]);

        self::assertSame(
            'Allocation counts grouped by gender.',
            $factory->descriptionForAxes(
                AnalysisAxisRef::breakdown(AnalysisDimensionKey::Gender->value),
                null,
                ChartPresentationType::Bar,
                AnalysisDataSourceKey::Allocations,
                AnalysisMetricKey::AllocationCount,
            ),
        );
    }

    public function testDescriptionForHospitalsSpeaksOfHospitals(): void
    {
        $factory = $this->factory([
            'stats.analysis_explorer.description.breakdown_total' => 'Allocation counts grouped by {dimension}.',
            'stats.analysis_explorer.description.hospitals_breakdown_total' => 'Hospitals grouped by {dimension}.',
            'stats.analysis_explorer.dimension.hospital_tier' => 'Care tier',
            'stats.analysis_explorer.dimension_inline.hospital_tier' => 'care tier',
        ]);

        self::assertSame(
            'Hospitals grouped by care tier.',
            $factory->descriptionForAxes(
                AnalysisAxisRef::breakdown(AnalysisDimensionKey::HospitalTier->value),
                null,
                ChartPresentationType::Bar,
                AnalysisDataSourceKey::Hospitals,
                AnalysisMetricKey::HospitalCount,
            ),
        );
    }

    public function testDescriptionForGenderOverTimeUsesGrainLabel(): void
    {
        $factory = $this->factory([
            'stats.analysis_explorer.description.breakdown_over_time' => '{grain} allocation counts split by {dimension}, shown as {chart}.',
            'stats.analysis_explorer.description.grain.month' => 'Monthly',
            'stats.analysis_explorer.allocations_by_dimension' => 'Allocations by {dimension}',
            'stats.analysis_explorer.dimension.gender' => 'Gender',
            'stats.analysis_explorer.dimension_inline.gender' => 'gender',
            'stats.analysis_explorer.chart.grouped_bar' => 'grouped bar chart',
        ]);

        self::assertSame(
            'Monthly allocation counts split by gender, shown as grouped bar chart.',
            $factory->descriptionForAxes(
                AnalysisAxisRef::time(AnalysisDimensionGrain::Month),
                AnalysisAxisRef::breakdown(AnalysisDimensionKey::Gender->value),
                ChartPresentationType::GroupedBar,
                AnalysisDataSourceKey::Allocations,
                AnalysisMetricKey::AllocationCount,
            ),
        );
    }

    public function testDescriptionForUrgencyByQuarterUsesDimensionAndTemporalLabel(): void
    {
        $factory = $this->factory([
            'stats.analysis_explorer.description.breakdown_by_temporal' => 'Allocation counts by {dimension}, grouped by {temporal}.',
            'stats.analysis_explorer.allocations_by_dimension_by_temporal' => 'Allocations by {dimension} per {temporal}',
            'stats.analysis_explorer.allocations_by_dimension' => 'Allocations by {dimension}',
            'stats.analysis_explorer.dimension.urgency' => 'Urgency',
            'stats.analysis_explorer.dimension_inline.urgency' => 'urgency',
            'stats.analysis_explorer.dimension.quarter' => 'quarter',
        ]);

        self::assertSame(
            'Allocation counts by urgency, grouped by quarter.',
            $factory->descriptionForAxes(
                AnalysisAxisRef::breakdown(AnalysisDimensionKey::Urgency->value),
                AnalysisAxisRef::time(AnalysisDimensionGrain::Quarter),
                ChartPresentationType::GroupedBar,
                AnalysisDataSourceKey::Allocations,
                AnalysisMetricKey::AllocationCount,
            ),
        );
    }

    public function testDescriptionForTimeYearLineUsesDedicatedText(): void
    {
        $factory = $this->factory([
            'stats.analysis_explorer.description.temporal_primary' => '{grain} allocation totals.',
            'stats.analysis_explorer.description.grain.year' => 'Yearly',
        ]);

        self::assertSame(
            'Yearly allocation totals.',
            $factory->descriptionForAxes(
                AnalysisAxisRef::time(AnalysisDimensionGrain::Year),
                null,
                ChartPresentationType::Line,
                AnalysisDataSourceKey::Allocations,
                AnalysisMetricKey::AllocationCount,
            ),
        );
    }

    public function testDescriptionForTimeDayUsesDedicatedText(): void
    {
        $factory = $this->factory([
            'stats.analysis_explorer.description.temporal_primary' => '{grain} allocation totals.',
            'stats.analysis_explorer.description.grain.day' => 'Daily',
        ]);

        self::assertSame(
            'Daily allocation totals.',
            $factory->descriptionForAxes(
                AnalysisAxisRef::time(AnalysisDimensionGrain::Day),
                null,
                ChartPresentationType::Line,
                AnalysisDataSourceKey::Allocations,
                AnalysisMetricKey::AllocationCount,
            ),
        );
    }

    /**
     * @param array<string, string> $map
     */
    private function factory(array $map): ExplorerDescriptionFactory
    {
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(
            static function (string $id, array $parameters = []) use ($map): string {
                $template = $map[$id] ?? $id;

                return strtr($template, array_combine(
                    array_map(static fn (string $key): string => '{'.$key.'}', array_keys($parameters)),
                    array_values($parameters),
                ));
            },
        );

        return new ExplorerDescriptionFactory($this->explorerDimensionLabels($translator), $this->explorerMetricLabels($translator), $translator);
    }
}
