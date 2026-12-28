import { Controller } from '@hotwired/stimulus';
import { withHiddenBarMarks } from '../lib/build-analysis-chart-options.js';
import { registerExportableChart } from '../lib/chart-export-registry.js';
import { buildHeatmapColorScale } from '../lib/build-analysis-heatmap-options.js';
import {
    buildHeatmapSeries,
    heatmapColumnIndexFromSeriesIndex,
    toggleHiddenCellLegend,
} from '../lib/build-heatmap-series.js';
import { formatChartMonthLabel } from '../lib/format-chart-month-label.js';
import { chartColors } from '../lib/chart-colors.js';
import { onThemeChange } from '../lib/chart-theme.js';
import { isolatedPointMarkers, lineMarkers } from '../lib/chart-markers.js';
import { formatCount, formatShare } from '../lib/format-number.js';
import { loadApexCharts } from '../lib/load-apexcharts.js';
import { pointTooltip } from '../lib/suppressed-cells.js';
import {
    levelTooltip,
    movingAverage,
    movingAverageWindow,
    partialPointMarkers,
    partialWindows,
} from '../lib/time-series-levels.js';
import { categoryTooltipTitle } from '../lib/chart-tooltip-title.js';

/* stimulusFetch: 'lazy' */
export default class extends Controller {
    static values = {
        payload: Object,
        seriesMode: { type: String, default: 'count' },
    };

    static targets = [
        'timeSeriesChart',
        'heatmapChart',
        'transportChart',
        'seriesModeCount',
        'seriesModeShare',
    ];

    connect() {
        this.stopThemeWatch = onThemeChange(this.element, () => this.redrawForTheme());
        this.instances = [];
        this.heatmapInstance = null;
        this.timeSeriesInstance = null;
        this._renderGeneration = (this._renderGeneration ?? 0) + 1;
        void this.renderAll(this._renderGeneration);
    }

    /** Redraws the charts with the data colours of the new colour scheme (#1320). */
    redrawForTheme() {
        this.disconnect();
        this.connect();
    }

    disconnect() {
        this.stopThemeWatch?.();
        this.stopThemeWatch = null;
        this._renderGeneration = (this._renderGeneration ?? 0) + 1;
        this.instances.forEach((chart) => chart.destroy());
        this.instances = [];
        // The heatmap is not in `instances`; destroy it here so a redraw leaves no stale chart.
        this.heatmapInstance?.destroy();
        this.heatmapInstance = null;
        this.timeSeriesInstance = null;
    }

    async renderAll(generation) {
        const ApexCharts = await loadApexCharts();
        if (generation !== this._renderGeneration) {
            return;
        }

        const payload = this.payloadValue ?? {};

        this.renderTimeSeries(ApexCharts, payload.timeSeries ?? {}, generation);
        this.renderHeatmap(ApexCharts, payload.heatmap ?? {}, generation);
        this.renderTransportChart(ApexCharts, payload.transport ?? {}, generation);
        this.syncSeriesModeButtons();
    }

    setSeriesMode(event) {
        const mode = event.params.mode;
        if (!mode || mode === this.seriesModeValue) {
            return;
        }

        this.seriesModeValue = mode;
        this._renderGeneration = (this._renderGeneration ?? 0) + 1;
        void this.renderTimeSeriesOnly(this._renderGeneration);
        this.syncSeriesModeButtons();
    }

    async renderTimeSeriesOnly(generation) {
        const ApexCharts = await loadApexCharts();
        if (generation !== this._renderGeneration) {
            return;
        }

        this.renderTimeSeries(ApexCharts, this.payloadValue?.timeSeries ?? {}, generation);
    }

    syncSeriesModeButtons() {
        if (this.hasSeriesModeCountTarget) {
            this.seriesModeCountTarget.classList.toggle('active', this.seriesModeValue === 'count');
        }
        if (this.hasSeriesModeShareTarget) {
            this.seriesModeShareTarget.classList.toggle('active', this.seriesModeValue === 'share');
        }
    }

    renderTimeSeries(ApexCharts, series, generation) {
        if (generation !== this._renderGeneration || !this.hasTimeSeriesChartTarget) {
            return;
        }

        if (this.timeSeriesInstance) {
            const previous = this.timeSeriesInstance;
            previous.destroy();
            this.timeSeriesInstance = null;
            this.instances = this.instances.filter((chart) => chart !== previous);
        }

        const labels = series.labels ?? [];
        // #1858: hidden points are gaps (null) and their tooltip shows the text.
        const suppressedLabels = series.suppressedLabels ?? [];
        // #2997: a missing point has no count and no share and leaves a gap.
        const levels = series.levels ?? [];
        const values =
            this.seriesModeValue === 'share'
                ? (series.shares ?? []).map((value, index) =>
                      value === null && !suppressedLabels[index] && levels[index] !== 'missing'
                          ? 0
                          : value,
                  )
                : (series.counts ?? []);
        const isShare = this.seriesModeValue === 'share';
        const element = this.timeSeriesChartTarget;
        const levelTexts = {
            missing: element.dataset.missingLabel ?? 'No data',
            partial: element.dataset.partialLabel ?? 'incomplete',
        };
        // #3199: only a chart with a label for it shows the moving average (the overview without closures).
        const windowSize = movingAverageWindow(labels);
        const movingAverageLabel =
            windowSize === 7
                ? element.dataset.movingAverageDaysLabel
                : element.dataset.movingAverageMonthsLabel;
        const showMovingAverage =
            !isShare && movingAverageLabel !== undefined && values.length >= windowSize;
        const averageIsPartial = partialWindows(levels, windowSize);
        const colors = showMovingAverage ? ['#206bc4', '#6c757d'] : ['#206bc4'];
        const chartSeries = [
            { name: element.dataset.seriesLabel ?? (isShare ? 'Share' : 'Count'), data: values },
        ];
        if (showMovingAverage) {
            chartSeries.push({ name: movingAverageLabel, data: movingAverage(values, windowSize) });
        }

        const chart = new ApexCharts(this.timeSeriesChartTarget, {
            chart: {
                type: 'line',
                height: 240,
                toolbar: { show: false },
                fontFamily: 'inherit',
                zoom: { enabled: false },
            },
            series: chartSeries,
            colors,
            xaxis: {
                categories: labels,
                tickAmount: Math.min(6, labels.length),
                labels: {
                    rotate: 0,
                    hideOverlappingLabels: true,
                    formatter: (value) => formatChartMonthLabel(value),
                },
            },
            tooltip: {
                x: {
                    formatter: categoryTooltipTitle(labels, formatChartMonthLabel),
                },
                y: {
                    formatter: (value, { seriesIndex, dataPointIndex } = {}) => {
                        if (seriesIndex === 1) {
                            return levelTooltip(
                                pointTooltip(value, null),
                                averageIsPartial[dataPointIndex] ? 'partial' : 'complete',
                                levelTexts,
                            );
                        }
                        if (suppressedLabels[dataPointIndex]) {
                            return suppressedLabels[dataPointIndex];
                        }
                        const empty = value === null || value === undefined;
                        const text = empty
                            ? ''
                            : isShare
                              ? formatShare(Number(value))
                              : pointTooltip(value, null);

                        return levelTooltip(text, levels[dataPointIndex], levelTexts);
                    },
                },
            },
            stroke: showMovingAverage
                ? { curve: 'straight', width: [3, 2], dashArray: [0, 6] }
                : { curve: 'straight', width: 3 },
            markers: lineMarkers(labels.length, {
                discrete: [
                    ...isolatedPointMarkers(chartSeries, colors, [0]),
                    ...partialPointMarkers(levels, 0, colors[0]),
                ],
            }),
            dataLabels: { enabled: false },
            yaxis: {
                min: 0,
                forceNiceScale: true,
                decimalsInFloat: isShare ? 1 : 0,
                labels: {
                    formatter: (value) =>
                        isShare
                            ? formatShare(Number(value), undefined, { dropZeroFraction: true })
                            : formatCount(value),
                },
            },
            legend: {
                show: showMovingAverage,
                position: 'top',
                horizontalAlign: 'right',
                fontSize: '12px',
                markers: { size: 4 },
            },
        });

        chart.render();
        registerExportableChart(this.timeSeriesChartTarget, chart);
        this.timeSeriesInstance = chart;
        this.instances.push(chart);
    }

    renderTransportChart(ApexCharts, transport, generation) {
        if (generation !== this._renderGeneration || !this.hasTransportChartTarget) {
            return;
        }

        const labels = transport.labels ?? [];
        // #2966: a hidden bucket has no bar; its tooltip shows the text.
        const suppressedLabels = [
            transport.closedSuppressedLabels ?? [],
            transport.totalSuppressedLabels ?? [],
        ];
        const shares = (values, labelsOfSeries) =>
            (values ?? []).map((value, index) => (labelsOfSeries[index] ? null : (value ?? 0)));
        const closedShares = shares(transport.closedShares, suppressedLabels[0]);
        const totalShares = shares(transport.totalShares, suppressedLabels[1]);
        if (!labels.length) {
            return;
        }

        const formatPercent = (value) => formatShare(Number(value));
        const axisFormatter = (value) =>
            formatShare(Number(value), undefined, { dropZeroFraction: true });

        const chart = new ApexCharts(this.transportChartTarget, {
            chart: {
                type: 'bar',
                height: 320,
                toolbar: { show: false },
                fontFamily: 'inherit',
                zoom: { enabled: false },
                stacked: false,
            },
            series: withHiddenBarMarks(
                [
                    { name: transport.closedLabel ?? 'Closed', data: closedShares },
                    { name: transport.totalLabel ?? 'Total', data: totalShares },
                ],
                labels,
                true,
                (seriesIndex, index) => Boolean(suppressedLabels[seriesIndex]?.[index]),
            ),
            colors: ['#206bc4', chartColors(this.element).neutralSeries],
            plotOptions: {
                bar: {
                    horizontal: true,
                    borderRadius: 2,
                    barHeight: '75%',
                },
            },
            xaxis: {
                categories: labels,
                labels: {
                    formatter: axisFormatter,
                },
            },
            tooltip: {
                // Shared over the category, so a hidden bar without area still shows its text.
                shared: true,
                intersect: false,
                y: {
                    formatter: (value, { seriesIndex, dataPointIndex } = {}) =>
                        suppressedLabels[seriesIndex]?.[dataPointIndex] ?? formatPercent(value),
                },
            },
            dataLabels: { enabled: false },
            legend: { show: true, position: 'top' },
        });

        chart.render();
        registerExportableChart(this.transportChartTarget, chart);
        this.instances.push(chart);
    }

    renderHeatmap(ApexCharts, heatmap, generation) {
        if (generation !== this._renderGeneration || !this.hasHeatmapChartTarget) {
            return;
        }

        if (this.heatmapInstance) {
            this.heatmapInstance.destroy();
            this.heatmapInstance = null;
        }

        const rowLabels = heatmap.rowLabels ?? [];
        const columnLabels = heatmap.columnLabels ?? [];
        const matrix = heatmap.matrix ?? [];
        const heatmapSuppressedLabels = heatmap.suppressedLabels ?? [];
        if (!rowLabels.length || !columnLabels.length) {
            return;
        }

        const colors = chartColors(this.element);
        const colorScale = buildHeatmapColorScale(matrix, colors.emptyCell);
        toggleHiddenCellLegend(this.heatmapChartTarget, matrix);
        const series = buildHeatmapSeries(columnLabels, rowLabels, matrix);

        const chart = new ApexCharts(this.heatmapChartTarget, {
            chart: {
                type: 'heatmap',
                height: 450,
                toolbar: { show: false },
                fontFamily: 'inherit',
            },
            colors: [colors.hiddenCell],
            plotOptions: {
                heatmap: {
                    radius: 2,
                    enableShades: false,
                    colorScale: {
                        min: colorScale.min,
                        max: Math.max(colorScale.max, 1),
                        ranges: colorScale.ranges,
                    },
                },
            },
            dataLabels: { enabled: false },
            legend: { show: false },
            series,
            xaxis: { type: 'category' },
            tooltip: {
                y: {
                    // #1858: a hidden cell is grey and its tooltip shows the text.
                    formatter: (value, { seriesIndex, dataPointIndex } = {}) =>
                        pointTooltip(
                            value,
                            heatmapSuppressedLabels[dataPointIndex]?.[
                                heatmapColumnIndexFromSeriesIndex(seriesIndex, columnLabels.length)
                            ],
                        ),
                },
            },
        });

        chart.render();
        registerExportableChart(this.heatmapChartTarget, chart);
        this.heatmapInstance = chart;
    }
}
