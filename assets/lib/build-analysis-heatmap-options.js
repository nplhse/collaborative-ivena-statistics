import { LIGHT_CHART_COLORS } from './chart-colors.js';
import { ANALYSIS_CHART_HEIGHT_PROFILE_EXPLORER } from './analysis-chart-height-profile.js';
import { buildHeatmapSeries, heatmapColumnIndexFromSeriesIndex } from './build-heatmap-series.js';
import { escapeTooltipSeriesName, escapeTooltipTitle } from './escaped-chart-labels.js';

const ANALYSIS_CHART_FONT_FAMILY =
    "Inter, -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif";

/**
 * @returns {string}
 */
function resolveAnalysisChartFontFamily() {
    if (typeof document !== 'undefined' && document.body) {
        const bodyFont = getComputedStyle(document.body).fontFamily;
        if (bodyFont && bodyFont !== 'inherit') {
            return bodyFont;
        }
    }

    return ANALYSIS_CHART_FONT_FAMILY;
}

const HEATMAP_COLORS = ['#2fb344', '#74b816', '#f59f00', '#f76707', '#d63939'];

/**
 * One hue from light to dark (Tabler primary) for heatmaps whose colour shows "more or less", not a rating (#1022).
 * The closure heatmap legend (_heatmap_legend.html.twig) shows the same colours.
 */
export const HEATMAP_SINGLE_HUE_COLORS = ['#d2e1f3', '#a6c4e7', '#6f9fd8', '#3d7cc9', '#1a569d'];

/**
 * @param {number[][]} matrix
 * @param {string} [emptyColor] colour of cells without cases, see chart-colors.js
 * @param {string[]} [palette] five colours from the lowest to the highest quintile
 */
export function buildHeatmapColorScale(
    matrix,
    emptyColor = LIGHT_CHART_COLORS.emptyCell,
    palette = HEATMAP_COLORS,
) {
    const values = matrix
        .flat()
        .filter((value) => value > 0)
        .sort((a, b) => a - b);
    const ranges = [{ from: 0, to: 0, color: emptyColor }];

    if (!values.length) {
        return { min: 0, max: 1, ranges };
    }

    const min = values[0];
    const max = values[values.length - 1];

    if (min === max) {
        ranges.push({ from: min, to: max, color: palette[2] });
        return { min: 0, max, ranges };
    }

    const valueAtPercentile = (percentile) => {
        const index = Math.min(
            values.length - 1,
            Math.max(0, Math.round(percentile * (values.length - 1))),
        );

        return values[index];
    };

    const breaks = [min];
    [0.2, 0.4, 0.6, 0.8].forEach((percentile) => {
        const value = valueAtPercentile(percentile);
        if (value > breaks[breaks.length - 1]) {
            breaks.push(value);
        }
    });
    if (max > breaks[breaks.length - 1]) {
        breaks.push(max);
    }

    const intervalCount = breaks.length - 1;
    for (let i = 0; i < intervalCount; i += 1) {
        const colorIndex = Math.min(
            palette.length - 1,
            Math.floor((i / intervalCount) * palette.length),
        );
        ranges.push({
            from: breaks[i],
            to: breaks[i + 1],
            color: palette[colorIndex],
        });
    }

    return { min: 0, max, ranges };
}

/**
 * @param {Record<string, unknown>} data
 * @param {{ chartHeightProfile?: string, colors?: import('./chart-colors.js').ChartColors }} [buildOptions]
 * @returns {import('apexcharts').ApexOptions | null}
 */
export function buildAnalysisHeatmapOptions(data, buildOptions = {}) {
    const rowLabels = Array.isArray(data.rowLabels) ? data.rowLabels : [];
    const columnLabels = Array.isArray(data.columnLabels) ? data.columnLabels : [];
    const matrix = Array.isArray(data.matrix) ? data.matrix : [];
    // #1859: hidden cells are null in the matrix and named in a parallel row × column list.
    const suppressedLabels = Array.isArray(data.suppressedLabels) ? data.suppressedLabels : [];

    if (rowLabels.length === 0 || columnLabels.length === 0) {
        return null;
    }

    const colorScale = buildHeatmapColorScale(
        matrix,
        (buildOptions.colors ?? LIGHT_CHART_COLORS).emptyCell,
    );
    const series = buildHeatmapSeries(columnLabels, rowLabels, matrix);
    const chartFontFamily = resolveAnalysisChartFontFamily();
    const profile = buildOptions.chartHeightProfile ?? '';
    const chartHeight =
        profile === ANALYSIS_CHART_HEIGHT_PROFILE_EXPLORER
            ? Math.min(640, Math.max(360, rowLabels.length * 32 + 112))
            : Math.min(520, Math.max(280, rowLabels.length * 28 + 96));

    return {
        chart: {
            type: 'heatmap',
            height: chartHeight,
            toolbar: { show: false },
            fontFamily: chartFontFamily,
        },
        colors: [HEATMAP_COLORS[0]],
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
        xaxis: {
            type: 'category',
            labels: {
                style: {
                    fontFamily: chartFontFamily,
                },
            },
        },
        yaxis: {
            labels: {
                style: {
                    fontFamily: chartFontFamily,
                },
            },
        },
        tooltip: {
            x: { formatter: escapeTooltipTitle },
            y: {
                title: { formatter: escapeTooltipSeriesName },
                formatter: (value, { seriesIndex, dataPointIndex } = {}) => {
                    const columnIndex = heatmapColumnIndexFromSeriesIndex(
                        seriesIndex,
                        columnLabels.length,
                    );
                    const suppressed = suppressedLabels[dataPointIndex]?.[columnIndex];
                    if (suppressed) {
                        return suppressed;
                    }

                    const numeric = typeof value === 'number' ? value : Number(value);
                    if (!Number.isFinite(numeric)) {
                        return '—';
                    }

                    if (data.percentScale === true || data.valueFormat === 'percent') {
                        const rounded = Math.round(numeric * 100) / 100;
                        return `${rounded}%`;
                    }

                    return numeric.toLocaleString();
                },
            },
        },
    };
}
