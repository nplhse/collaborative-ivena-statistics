import { LIGHT_CHART_COLORS } from './chart-colors.js';
import { ANALYSIS_CHART_HEIGHT_PROFILE_EXPLORER } from './analysis-chart-height-profile.js';
import { buildHeatmapSeries, heatmapColumnIndexFromSeriesIndex } from './build-heatmap-series.js';
import {
    escapeTooltipSeriesName,
    escapeTooltipTitle,
    tooltipLabelLookup,
} from './escaped-chart-labels.js';
import { mergeGapLabels } from './gap-labels.js';
import { formatShare } from './format-number.js';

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

/**
 * One hue from light to dark (Tabler primary): the colour shows "more or less", not a rating (#1022, #3011).
 * Neighbouring levels differ by the same contrast (1.45:1), and so does the lowest level from an empty cell in light mode.
 * The legend (@Statistics/_heatmap_legend.html.twig) shows the same colours.
 */
export const HEATMAP_COLORS = ['#abd0fd', '#79aeef', '#468ee1', '#1a71cb', '#17589e'];

/**
 * Colours of a difference between two sides in percentage points (#3460): orange is lower, blue is higher. Below 0.2
 * points the sides count as about equal. The strong colours start at half of the largest difference, but not below
 * 0.5 points, so that small differences look small.
 *
 * @param {number} maxAbsDelta largest difference in either direction, with one decimal like all differences
 * @param {import('./chart-colors.js').ChartColors} [colors]
 */
export function buildDifferenceHeatmapColorScale(maxAbsDelta, colors = LIGHT_CHART_COLORS) {
    const max = Math.max(maxAbsDelta, 1);
    // The limits lie between two values with one decimal, so no value belongs to two ranges.
    const equal = 0.15;
    const strong = Math.ceil(max * 5 - 1e-9) / 10 - 0.05;

    return {
        min: -max,
        max,
        ranges: [
            { from: -max, to: -strong, color: colors.muchLower },
            { from: -strong, to: -equal, color: colors.lower },
            { from: -equal, to: equal, color: colors.aboutEqual },
            { from: equal, to: strong, color: colors.higher },
            { from: strong, to: max, color: colors.muchHigher },
        ],
    };
}

/**
 * @param {number[][]} matrix
 * @param {string} [emptyColor] colour of cells without cases, see chart-colors.js
 */
export function buildHeatmapColorScale(matrix, emptyColor = LIGHT_CHART_COLORS.emptyCell) {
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
        ranges.push({ from: min, to: max, color: HEATMAP_COLORS[2] });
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
            HEATMAP_COLORS.length - 1,
            Math.floor((i / intervalCount) * HEATMAP_COLORS.length),
        );
        ranges.push({
            from: breaks[i],
            to: breaks[i + 1],
            color: HEATMAP_COLORS[colorIndex],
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
    // #2996: `absentLabels` names the cells without a value.
    const suppressedLabels = rowLabels.map((_label, row) =>
        mergeGapLabels(data.suppressedLabels?.[row], data.absentLabels?.[row]),
    );

    if (rowLabels.length === 0 || columnLabels.length === 0) {
        return null;
    }

    const colors = buildOptions.colors ?? LIGHT_CHART_COLORS;
    const colorScale = buildHeatmapColorScale(matrix, colors.emptyCell);
    const series = buildHeatmapSeries(columnLabels, rowLabels, matrix);
    const chartFontFamily = resolveAnalysisChartFontFamily();
    const tooltipLabel = tooltipLabelLookup(data.tooltipLabels);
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
            // ApexCharts hides the title of a heatmap tooltip by default; without it the row is missing.
            x: {
                show: true,
                formatter: (label) => escapeTooltipTitle(tooltipLabel(label)),
            },
            y: {
                title: { formatter: (name) => escapeTooltipSeriesName(tooltipLabel(name)) },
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
                        return formatShare(numeric);
                    }

                    return numeric.toLocaleString();
                },
            },
        },
    };
}
