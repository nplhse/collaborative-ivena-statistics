import { Controller } from '@hotwired/stimulus';
import { registerExportableChart } from '../lib/chart-export-registry.js';
import { wrapAxisLabel } from '../lib/wrap-axis-label.js';
import { buildHeatmapColorScale } from '../lib/build-analysis-heatmap-options.js';
import { chartColors } from '../lib/chart-colors.js';
import { isolatedPointMarkers, lineMarkers } from '../lib/chart-markers.js';
import { categoryTooltipTitle } from '../lib/chart-tooltip-title.js';
import { onThemeChange } from '../lib/chart-theme.js';
import {
    buildHeatmapSeries,
    heatmapColumnIndexFromSeriesIndex,
} from '../lib/build-heatmap-series.js';
import {
    buildAssignmentMixedChartOptions,
    buildVolumeRatioChartOptions,
    closureBucketLabel,
    formatClosureChartCount,
    placeClosureBandsBehind,
    profileAssignmentLineSeries,
    slotValue,
    volumeAssignmentLineSeries,
    volumeAssignmentTooltip,
} from '../lib/build-closure-course-chart-options.js';
import { formatChartMonthLabel } from '../lib/format-chart-month-label.js';
import { formatShare } from '../lib/format-number.js';
import { loadApexCharts } from '../lib/load-apexcharts.js';
import { levelTooltip, partialPointMarkers } from '../lib/time-series-levels.js';

function formatWholeHours(value, suffix) {
    const hours = Math.round(Number(value));
    const label = Number.isFinite(hours) ? String(hours) : '0';

    return suffix ? `${label} ${suffix}` : label;
}

const SHARE_COLORS = {
    none: '#9aa5b1',
    single: '#74c0fc',
    multiple: '#206bc4',
};

/* stimulusFetch: 'lazy' */
export default class extends Controller {
    static values = { payload: Object };
    static targets = [
        'timeSeriesChart',
        'heatmapChart',
        'shareChart',
        'specialityChart',
        'reasonChart',
        'volumeChart',
        'volumeRatioChart',
        'profileCourseChart',
    ];

    volumeChart = null;

    async connect() {
        this.stopThemeWatch = onThemeChange(this.element, () => this.redrawForTheme());
        this.charts = [];
        this.generation = (this.generation ?? 0) + 1;
        const generation = this.generation;
        const ApexCharts = await loadApexCharts();
        if (generation !== this.generation) return;

        const payload = this.payloadValue ?? {};
        if (this.hasTimeSeriesChartTarget) {
            await this.renderTimeSeries(ApexCharts, payload.timeSeries ?? {});
        }
        if (this.hasHeatmapChartTarget) {
            await this.renderHeatmap(ApexCharts, payload.heatmap ?? {});
        }
        const durationLoad = payload.durationLoad ?? {};
        if (this.hasShareChartTarget) {
            await this.renderShares(ApexCharts, durationLoad.shares ?? []);
        }
        if (this.hasSpecialityChartTarget) {
            await this.renderDistribution(
                ApexCharts,
                this.specialityChartTarget,
                durationLoad.specialities ?? [],
                durationLoad,
            );
        }
        if (this.hasReasonChartTarget) {
            await this.renderDistribution(
                ApexCharts,
                this.reasonChartTarget,
                durationLoad.reasons ?? [],
                durationLoad,
            );
        }
        if (this.hasVolumeChartTarget) {
            await this.renderVolume(ApexCharts, payload.volume ?? {}, payload.otherClosures ?? []);
        }
        if (this.hasVolumeRatioChartTarget) {
            await this.renderVolumeRatio(
                ApexCharts,
                payload.volume ?? {},
                payload.otherClosures ?? [],
            );
        }
        if (this.hasProfileCourseChartTarget) {
            for (const element of this.profileCourseChartTargets) {
                const course = JSON.parse(element.dataset.course ?? '{}');
                await this.renderProfileCourse(ApexCharts, element, course);
            }
        }
    }

    async renderTimeSeries(ApexCharts, payload) {
        const levels = payload.levels ?? [];
        // #3199: on the statistics overview the chart stands next to another one.
        const compact = payload.compact ?? false;
        const labels = payload.labels ?? [];
        const colors = ['#206bc4'];
        const series = [
            {
                name: payload.seriesLabel ?? 'Closure duration',
                data: payload.closedHours ?? [],
            },
        ];
        const chart = new ApexCharts(this.timeSeriesChartTarget, {
            chart: {
                type: 'line',
                height: compact ? 240 : 280,
                toolbar: { show: false },
                fontFamily: 'inherit',
                ...(compact ? { zoom: { enabled: false } } : {}),
            },
            series,
            colors,
            xaxis: {
                categories: labels,
                ...(compact ? { tickAmount: Math.min(6, labels.length) } : {}),
                labels: {
                    ...(compact ? { rotate: 0, hideOverlappingLabels: true } : {}),
                    formatter: (value) => formatChartMonthLabel(value),
                },
            },
            yaxis: {
                min: 0,
                ...(compact ? { forceNiceScale: true } : {}),
                labels: {
                    formatter: (value) =>
                        formatWholeHours(value, compact ? 'h' : payload.tooltipSuffix),
                },
            },
            tooltip: {
                x: { formatter: categoryTooltipTitle(labels, formatChartMonthLabel) },
                y: {
                    formatter: (value, { dataPointIndex } = {}) =>
                        levelTooltip(
                            formatWholeHours(value, payload.tooltipSuffix),
                            levels[dataPointIndex],
                            payload.levelTexts ?? {},
                        ),
                },
            },
            stroke: { width: 3, curve: 'straight' },
            markers: lineMarkers(labels.length, {
                discrete: [
                    ...isolatedPointMarkers(series, colors),
                    ...partialPointMarkers(levels, 0, colors[0]),
                ],
            }),
            dataLabels: { enabled: false },
            legend: { show: false },
        });
        this.charts.push(chart);
        await chart.render();
        registerExportableChart(this.timeSeriesChartTarget, chart);
    }

    async renderHeatmap(ApexCharts, payload) {
        const labels = payload.columnLabels ?? [];
        const matrix = payload.matrix ?? [];
        const colors = chartColors(this.element);
        const colorScale = buildHeatmapColorScale(matrix, colors.emptyCell);
        const chart = new ApexCharts(this.heatmapChartTarget, {
            chart: {
                type: 'heatmap',
                height: 420,
                toolbar: { show: false },
                fontFamily: 'inherit',
            },
            series: buildHeatmapSeries(labels, payload.rowLabels ?? [], matrix),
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
            tooltip: {
                custom: ({ seriesIndex, dataPointIndex, w }) => {
                    const slot = heatmapColumnIndexFromSeriesIndex(seriesIndex, labels.length);
                    const value = w.config.series[seriesIndex].data[dataPointIndex].y;
                    return `<div class="p-2"><strong>${Number(value).toFixed(1)} ${payload.durationLabel ?? 'hours'}</strong><br>${labels[slot] ?? ''}</div>`;
                },
            },
        });
        this.charts.push(chart);
        await chart.render();
        registerExportableChart(this.heatmapChartTarget, chart);
    }

    async renderShares(ApexCharts, shares) {
        if (!Array.isArray(shares) || shares.length === 0) {
            return;
        }

        const chart = new ApexCharts(this.shareChartTarget, {
            chart: {
                type: 'bar',
                height: 160,
                stacked: true,
                stackType: '100%',
                toolbar: { show: false },
                fontFamily: 'inherit',
            },
            series: shares.map((share) => ({ name: share.name, data: [share.seconds] })),
            colors: shares.map((share) => SHARE_COLORS[share.key] ?? '#206bc4'),
            plotOptions: { bar: { horizontal: true, barHeight: '48%' } },
            xaxis: {
                categories: [''],
                labels: { show: false },
                axisBorder: { show: false },
                axisTicks: { show: false },
            },
            yaxis: { labels: { show: false } },
            legend: { position: 'bottom', horizontalAlign: 'left' },
            dataLabels: { enabled: false },
            tooltip: {
                y: {
                    formatter: (_value, opts) => {
                        const share = shares[opts.seriesIndex] ?? {};
                        return `${share.percentLabel ?? ''} · ${share.duration ?? ''}`;
                    },
                },
            },
        });
        this.charts.push(chart);
        await chart.render();
        registerExportableChart(this.shareChartTarget, chart);
    }

    async renderDistribution(ApexCharts, element, groups, durationLoad) {
        if (!element || !Array.isArray(groups) || groups.length === 0) {
            return;
        }

        const axisLabel = durationLoad.axisLabel ?? '';
        const labels = durationLoad.tooltipLabels ?? {};
        const hasBox = groups.some((group) => group.mode === 'box' && Array.isArray(group.box));
        const options = hasBox
            ? this.boxPlotOptions(groups, durationLoad, 420, axisLabel, labels)
            : this.pointPlotOptions(
                  groups,
                  durationLoad,
                  Math.max(240, groups.length * 56 + 80),
                  axisLabel,
                  labels,
              );
        const chart = new ApexCharts(element, options);
        this.charts.push(chart);
        await chart.render();
        registerExportableChart(element, chart);
    }

    boxPlotOptions(groups, durationLoad, height, axisLabel, labels) {
        const boxData = [];
        const pointColumns = [];
        const outlierColumns = [];
        groups.forEach((group, index) => {
            if (group.mode === 'box' && Array.isArray(group.box)) {
                const outliers = Array.isArray(group.outliers) ? group.outliers : [];
                boxData.push({ x: group.label, y: group.box, points: outliers });
                if (outliers.length > 0) {
                    outlierColumns.push(index);
                }
                return;
            }
            // Fewer than five observations stay points, but still need their own column.
            const values = Array.isArray(group.points) ? group.points : [];
            const anchor = values.length > 0 ? values[0] : 0;
            boxData.push({
                x: group.label,
                y: [anchor, anchor, anchor, anchor, anchor],
                points: values,
            });
            pointColumns.push(index);
        });
        const series = [{ name: durationLoad.boxName ?? '', type: 'boxPlot', data: boxData }];
        const colors = ['#206bc4'];
        let outlierSeriesIndex = -1;
        let pointSeriesIndex = -1;
        if (outlierColumns.length > 0) {
            outlierSeriesIndex = series.length;
            series.push({ name: durationLoad.outlierName ?? '', type: 'scatter', data: [] });
            colors.push('#d63939');
        }
        if (pointColumns.length > 0) {
            pointSeriesIndex = series.length;
            series.push({ name: durationLoad.pointName ?? '', type: 'scatter', data: [] });
            colors.push('#206bc4');
        }
        // ApexCharts does not reserve enough room for slanted labels: about 6 px per character at 60 degrees.
        const slantedLabelHeight = Math.max(...groups.map((group) => group.label.length)) * 6;
        const paint = (chart) => {
            paintDurationPoints(
                chart,
                pointColumns,
                outlierColumns,
                outlierSeriesIndex,
                pointSeriesIndex,
            );
        };

        return {
            chart: {
                type: 'boxPlot',
                height,
                toolbar: { show: false },
                fontFamily: 'inherit',
                zoom: { enabled: false },
                events: {
                    beforeMount: paint,
                    mounted: paint,
                    updated: paint,
                    animationEnd: paint,
                },
            },
            series,
            colors,
            plotOptions: {
                boxPlot: {
                    colors: { upper: '#206bc4', lower: '#206bc4' },
                    points: {
                        show: true,
                        size: 4,
                        jitter: 0.35,
                        opacity: 1,
                        strokeWidth: 0,
                        fillColor: '#d63939',
                    },
                },
            },
            xaxis: {
                type: 'category',
                categories: groups.map((group) => group.label),
                labels: {
                    // #1022: long names wrap onto several lines instead of being cut off.
                    trim: false,
                    rotate: 0,
                    hideOverlappingLabels: false,
                    formatter: (value) => wrapAxisLabel(value),
                    style: { fontFamily: 'inherit' },
                },
            },
            responsive: [
                {
                    // #3401: below this width the wrapped names overlap.
                    breakpoint: 768,
                    options: {
                        chart: { height: 300 + slantedLabelHeight },
                        grid: { padding: { left: 24 } },
                        xaxis: {
                            labels: {
                                rotate: -60,
                                rotateAlways: true,
                                minHeight: slantedLabelHeight,
                                maxHeight: slantedLabelHeight,
                                formatter: (value) => value,
                            },
                        },
                    },
                },
            ],
            yaxis: durationValueAxis(groups, axisLabel, durationLoad.units),
            legend: { position: 'bottom', horizontalAlign: 'left' },
            dataLabels: { enabled: false },
            tooltip: {
                custom: ({ seriesIndex, dataPointIndex, w }) => {
                    const point = w.config.series[seriesIndex]?.data?.[dataPointIndex];
                    const label = typeof point?.x === 'string' ? point.x : point?.y;
                    return distributionTooltip(
                        groups.find((group) => group.label === label),
                        labels,
                    );
                },
            },
        };
    }

    pointPlotOptions(groups, durationLoad, height, axisLabel, labels) {
        return {
            chart: {
                type: 'scatter',
                height,
                toolbar: { show: false },
                fontFamily: 'inherit',
                zoom: { enabled: false },
            },
            series: [
                {
                    name: durationLoad.pointName ?? '',
                    data: groups.flatMap((group) =>
                        (group.points ?? []).map((value) => ({ x: value, y: group.label })),
                    ),
                },
            ],
            colors: ['#206bc4'],
            markers: { size: 7 },
            xaxis: {
                type: 'numeric',
                ...durationValueAxis(groups, axisLabel, durationLoad.units),
            },
            yaxis: {
                type: 'category',
                categories: groups.map((group) => group.label),
                labels: {
                    maxWidth: 240,
                    formatter: (value) => wrapAxisLabel(value),
                    style: { fontFamily: 'inherit' },
                },
            },
            legend: { show: false },
            tooltip: {
                custom: ({ seriesIndex, dataPointIndex, w }) => {
                    const point = w.config.series[seriesIndex]?.data?.[dataPointIndex];
                    return distributionTooltip(
                        groups.find((group) => group.label === point?.y),
                        labels,
                    );
                },
            },
        };
    }

    async renderVolume(ApexCharts, volume, otherClosures) {
        if ((volume.categories ?? []).length === 0) {
            return;
        }
        const volumeChartRoot = this.volumeChartTarget;
        const built = buildAssignmentMixedChartOptions({
            lineSeries: volumeAssignmentLineSeries(volume),
            barSeries: volume.barSeries ?? {},
            chartData: volume,
            otherClosures,
            chartRoot: volumeChartRoot,
            height: 320,
            colorProfile: 'volume',
            tooltip: () => '',
        });
        built.options.tooltip.custom = ({ dataPointIndex, w }) =>
            volumeAssignmentTooltip(w, dataPointIndex, {
                ...volume,
                otherClosureAt: built.otherClosureAt,
            });
        const chart = new ApexCharts(volumeChartRoot, built.options);
        this.volumeChart = chart;
        this.charts.push(chart);
        await chart.render();
        registerExportableChart(volumeChartRoot, chart);
        placeClosureBandsBehind(volumeChartRoot);
    }

    async renderProfileCourse(ApexCharts, element, course) {
        const categories = course.categories ?? [];
        const hasLine = (course.observed ?? []).some(
            (value) => value !== null && value !== undefined,
        );
        if (categories.length === 0 || !hasLine) {
            element.textContent = course.suppressedLabel ?? '';
            return;
        }
        const lineSeries = profileAssignmentLineSeries(course);
        const { options, barEntries } = buildAssignmentMixedChartOptions({
            lineSeries,
            barSeries: course.barSeries ?? {},
            chartData: course,
            otherClosures: [],
            chartRoot: element,
            height: 280,
            colorProfile: 'profile',
            tooltip: ({ dataPointIndex, w }) => {
                const point = course.points?.[dataPointIndex] ?? {};
                if (point.suppressed) {
                    return `<div class="p-2">${course.suppressedLabel ?? ''} · ${point.events ?? 0}</div>`;
                }
                const share = formatShare(Number(point.reliableShare ?? 0) * 100);
                const closureShare = Number(point.closureShare ?? 0) * 100;
                const closureLine =
                    closureShare > 0
                        ? `<br>${course.closureShareLabel ?? 'In Schließung'}: ${formatShare(closureShare)}`
                        : '';
                const spread =
                    point.q1 === null || point.q1 === undefined
                        ? ''
                        : `<br>${course.spreadLabel ?? ''}: ${Number(point.q1).toFixed(2)}–${Number(point.q3).toFixed(2)}`;
                const lineCount = lineSeries.length;
                const barLines = barEntries
                    .map((entry, index) => {
                        const value = slotValue(
                            w.config.series[lineCount + index]?.data?.[dataPointIndex],
                        );
                        if (value === null || value === undefined) {
                            return '';
                        }
                        return `<br>${entry.meta.name}: ${formatClosureChartCount(value)}`;
                    })
                    .join('');

                return `<div class="p-2"><strong>${closureBucketLabel(course, dataPointIndex)}</strong><br>${course.eventsLabel ?? ''}: ${point.events ?? 0}<br>${course.qualityLabel ?? ''}: ${share}${closureLine}${spread}${barLines}</div>`;
            },
        });
        const chart = new ApexCharts(element, options);
        this.charts.push(chart);
        await chart.render();
        registerExportableChart(element, chart);
        placeClosureBandsBehind(element);
    }

    async renderVolumeRatio(ApexCharts, volume, otherClosures) {
        if ((volume.categories ?? []).length === 0) {
            return;
        }
        const ratioTarget = this.volumeRatioChartTarget;
        const { options, otherClosureAt } = buildVolumeRatioChartOptions(
            volume,
            otherClosures,
            ratioTarget,
            ({ dataPointIndex, w }) => {
                const category = closureBucketLabel(volume, dataPointIndex);
                const rows = w.config.series
                    .map((series) => {
                        const value = slotValue(series.data?.[dataPointIndex]);
                        if (value === null || value === undefined) {
                            return '';
                        }
                        return `<div>${series.name}: ${formatShare(Number(value), undefined, { dropZeroFraction: true })}</div>`;
                    })
                    .filter(Boolean)
                    .join('');
                const otherClosure = otherClosureAt[dataPointIndex]
                    ? `<div>${volume.otherClosureHint ?? 'Andere Schließung'}: ${otherClosureAt[dataPointIndex]}</div>`
                    : '';

                return `<div class="p-2"><strong>${category}</strong>${otherClosure}${rows}</div>`;
            },
        );
        const chart = new ApexCharts(ratioTarget, options);
        this.charts.push(chart);
        await chart.render();
        registerExportableChart(ratioTarget, chart);
        placeClosureBandsBehind(ratioTarget);
    }

    resize() {
        (this.charts ?? []).forEach((chart) => {
            if (typeof chart.resize === 'function') {
                chart.resize();
            }
        });
    }

    /** Redraws the charts with the data colours of the new colour scheme (#1320). */
    redrawForTheme() {
        this.disconnect();
        void this.connect();
    }

    disconnect() {
        this.stopThemeWatch?.();
        this.stopThemeWatch = null;
        this.generation = (this.generation ?? 0) + 1;
        (this.charts ?? []).forEach((chart) => chart.destroy());
        this.charts = [];
        this.volumeChart = null;
    }
}

function paintDurationPoints(
    chart,
    pointColumns,
    outlierColumns,
    outlierSeriesIndex,
    pointSeriesIndex,
) {
    const root = chart?.el;
    if (!root) {
        return;
    }
    // A <style> element applies to the whole page. Two duration charts would
    // otherwise hide each other's boxes whenever a column index matches.
    const pointColumnSet = new Set(pointColumns);
    root.querySelectorAll('.apexcharts-boxPlot-area').forEach((element) => {
        if (!pointColumnSet.has(Number(element.getAttribute('j')))) {
            return;
        }
        element.style.stroke = 'transparent';
        element.style.fill = 'transparent';
    });
    root.querySelectorAll('.apexcharts-boxPlot-points').forEach((element) => {
        if (!pointColumnSet.has(Number(element.getAttribute('j')))) {
            return;
        }
        element.style.fill = '#206bc4';
        element.style.stroke = '#206bc4';
    });

    const collapsed = new Set(chart.w?.globals?.collapsedSeriesIndices ?? []);
    const hideOutliers = outlierSeriesIndex >= 0 && collapsed.has(outlierSeriesIndex);
    const hidePoints = pointSeriesIndex >= 0 && collapsed.has(pointSeriesIndex);
    root.querySelectorAll('.apexcharts-boxPlot-points').forEach((element) => {
        const index = Number(element.getAttribute('j'));
        const hidden =
            (hideOutliers && outlierColumns.includes(index)) ||
            (hidePoints && pointColumns.includes(index));
        element.style.display = hidden ? 'none' : '';
    });
}

const DURATION_AXIS_BANDS = [
    { limit: 60, step: 15 },
    { limit: 180, step: 30 },
    { limit: 360, step: 60 },
    { limit: 720, step: 120 },
    { limit: 1440, step: 240 },
];

function maxDurationMinutes(groups) {
    let max = 0;
    groups.forEach((group) => {
        [group.box, group.outliers, group.points].forEach((values) => {
            if (!Array.isArray(values)) {
                return;
            }
            values.forEach((value) => {
                const minutes = Number(value);
                if (Number.isFinite(minutes) && minutes > max) {
                    max = minutes;
                }
            });
        });
    });

    return max;
}

function durationAxisScale(observedMinutes) {
    const observed = Number.isFinite(observedMinutes) ? Math.max(0, observedMinutes) : 0;
    const band = DURATION_AXIS_BANDS.find((entry) => observed <= entry.limit);
    if (band) {
        return { max: band.limit, tickAmount: band.limit / band.step };
    }

    const step = 360;
    const max = Math.ceil(observed / step) * step;

    return { max, tickAmount: max / step };
}

function durationValueAxis(groups, title, units) {
    const scale = durationAxisScale(maxDurationMinutes(groups));

    return {
        min: 0,
        max: scale.max,
        tickAmount: scale.tickAmount,
        forceNiceScale: false,
        title: { text: title },
        labels: { formatter: (value) => formatAxisMinutes(value, units) },
    };
}

function formatAxisMinutes(value, units) {
    const minutes = Math.round(Number(value));
    if (!Number.isFinite(minutes)) {
        return '';
    }
    const absolute = Math.abs(minutes);
    const sign = minutes < 0 ? '-' : '';
    if (absolute < 60) {
        return `${sign}${absolute}\u00a0${units.minute}`;
    }
    if (absolute < 1440) {
        const hours = Math.floor(absolute / 60);
        const rest = absolute % 60;
        const text = `${sign}${hours}\u00a0${units.hour}`;
        return rest > 0 ? `${text} ${rest}\u00a0${units.minute}` : text;
    }
    const days = Math.floor(absolute / 1440);
    const hours = Math.floor((absolute % 1440) / 60);
    const text = `${sign}${days}\u00a0${units.day}`;
    return hours > 0 ? `${text} ${hours}\u00a0${units.hour}` : text;
}

function distributionTooltip(group, labels) {
    if (!group?.tooltip) {
        return '';
    }
    const rows = [
        [labels.count, group.tooltip.count],
        [labels.median, group.tooltip.median],
        [labels.q1, group.tooltip.q1],
        [labels.q3, group.tooltip.q3],
        [labels.minimum, group.tooltip.minimum],
        [labels.maximum, group.tooltip.maximum],
    ];
    const body = rows.map(([name, value]) => `${name}: ${value}`).join('<br>');

    return `<div class="p-2"><strong>${group.label}</strong><br>${body}</div>`;
}
