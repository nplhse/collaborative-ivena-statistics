import { Controller } from '@hotwired/stimulus';
import { withHiddenBarMarks } from '../lib/build-analysis-chart-options.js';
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
import { registerExportableChart } from '../lib/chart-export-registry.js';
import { formatCount } from '../lib/format-number.js';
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

// ApexCharts also passes the names of the categories of a horizontal bar chart.
const formatAxisValue = (value) => (typeof value === 'number' ? formatCount(value) : value);

/* stimulusFetch: 'lazy' */
export default class extends Controller {
    static values = {
        payload: Object,
        heatmapMode: { type: String, default: 'dayTime' },
        casesLabel: { type: String, default: 'Cases' },
    };

    static targets = [
        'timeSeriesChart',
        'ageGroupsChart',
        'transportTimeChart',
        'heatmapChart',
        'heatmapModeDayTime',
        'heatmapModeShift',
    ];

    connect() {
        this.stopThemeWatch = onThemeChange(this.element, () => this.redrawForTheme());
        this.instances = [];
        this.heatmapInstance = null;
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
    }

    async renderAll(generation) {
        const ApexCharts = await loadApexCharts();
        if (generation !== this._renderGeneration) {
            return;
        }

        const payload = this.payloadValue ?? {};

        if (this.hasTimeSeriesChartTarget) {
            this.renderTimeSeriesChart(
                ApexCharts,
                this.timeSeriesChartTarget,
                payload.timeSeries?.labels ?? [],
                payload.timeSeries?.values ?? [],
                generation,
                payload.timeSeries?.suppressedLabels ?? [],
                payload.timeSeries?.levels ?? [],
            );
        }

        if (this.hasAgeGroupsChartTarget) {
            const labels = JSON.parse(this.ageGroupsChartTarget.dataset.ageGroupLabels ?? '[]');
            const values = JSON.parse(this.ageGroupsChartTarget.dataset.ageGroupValues ?? '[]');
            const suppressed = JSON.parse(
                this.ageGroupsChartTarget.dataset.ageGroupSuppressed ?? '[]',
            );
            this.renderBarChart(
                ApexCharts,
                this.ageGroupsChartTarget,
                labels,
                values,
                { type: 'bar', height: 260, horizontal: false, suppressed },
                generation,
            );
        }

        if (this.hasTransportTimeChartTarget) {
            const labels = JSON.parse(
                this.transportTimeChartTarget.dataset.transportTimeLabels ?? '[]',
            );
            const values = JSON.parse(
                this.transportTimeChartTarget.dataset.transportTimeValues ?? '[]',
            );
            const suppressed = JSON.parse(
                this.transportTimeChartTarget.dataset.transportTimeSuppressed ?? '[]',
            );
            this.renderBarChart(
                ApexCharts,
                this.transportTimeChartTarget,
                labels,
                values,
                { type: 'bar', height: 280, horizontal: true, barHeight: '70%', suppressed },
                generation,
            );
        }

        this.renderHeatmap(ApexCharts, this.currentHeatmapPayload(payload), generation);
        this.syncHeatmapModeButtons();
    }

    setHeatmapMode(event) {
        const mode = event.params.mode;
        if (!mode || mode === this.heatmapModeValue) {
            return;
        }

        this.heatmapModeValue = mode;
        this._renderGeneration = (this._renderGeneration ?? 0) + 1;
        void this.renderHeatmapOnly(this._renderGeneration);
    }

    async renderHeatmapOnly(generation) {
        const ApexCharts = await loadApexCharts();
        if (generation !== this._renderGeneration) {
            return;
        }

        const payload = this.payloadValue ?? {};
        this.renderHeatmap(ApexCharts, this.currentHeatmapPayload(payload), generation);
        this.syncHeatmapModeButtons();
    }

    currentHeatmapPayload(payload) {
        return this.heatmapModeValue === 'shift'
            ? (payload.heatmapShift ?? {})
            : (payload.heatmapDayTime ?? {});
    }

    syncHeatmapModeButtons() {
        if (this.hasHeatmapModeDayTimeTarget) {
            this.heatmapModeDayTimeTarget.classList.toggle(
                'active',
                this.heatmapModeValue === 'dayTime',
            );
        }
        if (this.hasHeatmapModeShiftTarget) {
            this.heatmapModeShiftTarget.classList.toggle(
                'active',
                this.heatmapModeValue === 'shift',
            );
        }
    }

    renderTimeSeriesChart(
        ApexCharts,
        element,
        labels,
        values,
        generation,
        suppressedLabels = [],
        levels = [],
    ) {
        if (generation !== this._renderGeneration || !element) {
            return;
        }

        // #2997: a fixed calendar window; a window with a gap or a hidden point has no average.
        const windowSize = movingAverageWindow(labels);
        const showMovingAverage = values.length >= windowSize;
        const movingAverageLabel =
            (windowSize === 7
                ? element.dataset.movingAverageDaysLabel
                : element.dataset.movingAverageMonthsLabel) ?? 'Moving average';
        const levelTexts = {
            missing: element.dataset.missingLabel ?? 'No data',
            partial: element.dataset.partialLabel ?? 'incomplete',
        };
        const averageIsPartial = partialWindows(levels, windowSize);
        const series = [{ name: this.casesLabelValue, data: values }];
        const colors = showMovingAverage ? ['#206bc4', '#6c757d'] : ['#206bc4'];

        if (showMovingAverage) {
            series.push({
                name: movingAverageLabel,
                data: movingAverage(values, windowSize),
            });
        }

        const chart = new ApexCharts(element, {
            chart: {
                type: 'line',
                height: 240,
                toolbar: { show: false },
                fontFamily: 'inherit',
                zoom: { enabled: false },
            },
            series,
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
                        const text = pointTooltip(
                            value,
                            seriesIndex === 0 ? suppressedLabels[dataPointIndex] : null,
                        );
                        if (seriesIndex === 0) {
                            return levelTooltip(text, levels[dataPointIndex], levelTexts);
                        }

                        return averageIsPartial[dataPointIndex] && text !== ''
                            ? `${text} (${levelTexts.partial})`
                            : text;
                    },
                },
            },
            stroke: showMovingAverage
                ? { curve: 'straight', width: [3, 2], dashArray: [0, 6] }
                : { curve: 'straight', width: 3 },
            markers: lineMarkers(labels.length, {
                discrete: [
                    ...isolatedPointMarkers(series, colors, [0]),
                    ...partialPointMarkers(levels, 0, colors[0]),
                ],
            }),
            dataLabels: { enabled: false },
            yaxis: {
                min: 0,
                forceNiceScale: true,
                decimalsInFloat: 0,
                labels: {
                    formatter: (value) => formatCount(value),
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
        registerExportableChart(element, chart);
        this.instances.push(chart);
    }

    renderBarChart(ApexCharts, element, labels, values, options, generation) {
        if (generation !== this._renderGeneration || !element) {
            return;
        }

        const chartConfig = {
            chart: {
                type: options.type,
                height: options.height,
                toolbar: { show: false },
                fontFamily: 'inherit',
                zoom: { enabled: false },
            },
            series: withHiddenBarMarks(
                [{ name: this.casesLabelValue, data: values }],
                labels,
                options.horizontal ?? false,
                (_, index) => Boolean(options.suppressed?.[index]),
            ),
            xaxis: {
                categories: labels,
                tickAmount: options.sparseTicks ? Math.min(6, labels.length) : undefined,
                labels: {
                    rotate: options.labelRotate ?? 0,
                    hideOverlappingLabels: true,
                    formatter: options.horizontal
                        ? formatAxisValue
                        : (value) => (options.sparseTicks ? formatChartMonthLabel(value) : value),
                },
            },
            ...(options.horizontal ? {} : { yaxis: { labels: { formatter: formatAxisValue } } }),
            dataLabels: { enabled: false },
            stroke: {
                curve: 'smooth',
                width: 0,
            },
            fill: { opacity: 1 },
            tooltip: {
                y: {
                    // #1858: a hidden bar (null) shows its text instead of a count.
                    formatter: (value, { dataPointIndex } = {}) =>
                        pointTooltip(value, (options.suppressed ?? [])[dataPointIndex]),
                },
            },
        };

        if (options.type === 'bar') {
            chartConfig.plotOptions = {
                bar: {
                    horizontal: options.horizontal ?? false,
                    borderRadius: 3,
                    columnWidth: options.horizontal ? undefined : '55%',
                    barHeight: options.horizontal ? (options.barHeight ?? '70%') : undefined,
                },
            };
        }

        const chart = new ApexCharts(element, chartConfig);

        chart.render();
        registerExportableChart(element, chart);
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
        const suppressedLabels = heatmap.suppressedLabels ?? [];
        const colors = chartColors(this.element);
        const colorScale = buildHeatmapColorScale(matrix, colors.emptyCell);
        toggleHiddenCellLegend(this.heatmapChartTarget, matrix);

        const series = buildHeatmapSeries(columnLabels, rowLabels, matrix);

        const chart = new ApexCharts(this.heatmapChartTarget, {
            chart: {
                type: 'heatmap',
                height: 300,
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
                    formatter: (value, { seriesIndex, dataPointIndex } = {}) => {
                        const columnIndex = heatmapColumnIndexFromSeriesIndex(
                            seriesIndex,
                            columnLabels.length,
                        );

                        return pointTooltip(value, suppressedLabels[dataPointIndex]?.[columnIndex]);
                    },
                },
            },
        });

        chart.render();
        registerExportableChart(this.heatmapChartTarget, chart);
        this.heatmapInstance = chart;
    }
}
