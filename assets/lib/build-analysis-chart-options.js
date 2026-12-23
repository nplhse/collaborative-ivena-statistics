import { LIGHT_CHART_COLORS } from './chart-colors.js';
import { isolatedPointMarkers, lineMarkers } from './chart-markers.js';
import { buildAnalysisHeatmapOptions } from './build-analysis-heatmap-options.js';
import { ANALYSIS_CHART_HEIGHT_PROFILE_EXPLORER } from './analysis-chart-height-profile.js';
import {
    escapeLegendText,
    escapeTooltipSeriesName,
    escapeTooltipTitle,
} from './escaped-chart-labels.js';
import { mergeGapLabels } from './gap-labels.js';
import { categoryTooltipTitle } from './chart-tooltip-title.js';
import { formatShare } from './format-number.js';

/**
 * Tabler default sans stack — used when ApexCharts cannot resolve `inherit` (e.g. PNG export).
 */
export const ANALYSIS_CHART_FONT_FAMILY =
    "Inter, -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif";

/**
 * @returns {string}
 */
export function resolveAnalysisChartFontFamily() {
    if (typeof document !== 'undefined' && document.body) {
        const bodyFont = getComputedStyle(document.body).fontFamily;
        if (bodyFont && bodyFont !== 'inherit') {
            return bodyFont;
        }
    }

    return ANALYSIS_CHART_FONT_FAMILY;
}

/**
 * @param {unknown} text
 * @param {{ offsetX?: number, offsetY?: number }} offsets
 * @returns {{ text?: string, offsetX?: number, offsetY?: number, style?: Record<string, string|number> }}
 */
function buildAxisTitleConfig(text, offsets = {}) {
    // ApexCharts reads `axis.title.text` unconditionally; never return undefined.
    if (typeof text !== 'string' || text.trim() === '') {
        return { text: undefined };
    }

    return {
        text,
        offsetX: offsets.offsetX ?? 0,
        offsetY: offsets.offsetY ?? 0,
        style: {
            fontFamily: resolveAnalysisChartFontFamily(),
            fontSize: '12px',
            fontWeight: 500,
        },
    };
}

export { ANALYSIS_CHART_HEIGHT_PROFILE_EXPLORER } from './analysis-chart-height-profile.js';

/**
 * @param {boolean} isMulti
 * @param {number} seriesCount
 * @param {string} [profile]
 */
export function getAnalysisChartHeight(isMulti, seriesCount, profile = '') {
    if (profile === ANALYSIS_CHART_HEIGHT_PROFILE_EXPLORER) {
        if (isMulti && seriesCount > 6) {
            return 500;
        }

        if (isMulti) {
            return 460;
        }

        return 440;
    }

    if (isMulti && seriesCount > 6) {
        return 420;
    }

    if (isMulti) {
        return 380;
    }

    return 360;
}

/**
 * @param {{
 *   isMulti: boolean,
 *   seriesCount: number,
 *   horizontal?: boolean,
 *   labelCount?: number,
 *   profile?: string,
 * }} params
 */
export function resolveAnalysisChartHeight({
    isMulti,
    seriesCount,
    horizontal = false,
    labelCount = 0,
    profile = '',
}) {
    let height = getAnalysisChartHeight(isMulti, seriesCount, profile);

    if (profile === ANALYSIS_CHART_HEIGHT_PROFILE_EXPLORER && horizontal && labelCount > 0) {
        height = Math.min(680, Math.max(height, labelCount * 28 + 120));
    }

    return height;
}

/**
 * @param {Record<string, unknown>} [buildOptions]
 * @returns {string}
 */
function resolveChartHeightProfile(buildOptions) {
    const profile = buildOptions?.chartHeightProfile;
    return typeof profile === 'string' ? profile : '';
}

const MULTI_SERIES_COLORS = [
    '#206bc4',
    '#d63939',
    '#74b816',
    '#fab005',
    '#ae3ec9',
    '#15aabf',
    '#fd7e14',
    '#7048e8',
];

/**
 * Builds ApexCharts options from the analysis chart spec payload.
 *
 * @param {Record<string, unknown>} data
 * @param {Record<string, unknown>} [buildOptions] `colors` (from chart-colors.js) defaults to the light colours
 * @returns {import('apexcharts').ApexOptions | null}
 */
export function buildAnalysisChartOptions(data, buildOptions = {}) {
    if (!data || typeof data !== 'object') {
        return null;
    }

    const chartHeightProfile = resolveChartHeightProfile(buildOptions);
    const colors = buildOptions.colors ?? LIGHT_CHART_COLORS;

    if (data.chartType === 'heatmap') {
        return buildAnalysisHeatmapOptions(data, { chartHeightProfile, colors });
    }

    if (data.chartType === 'boxPlot') {
        const series = Array.isArray(data.series) ? data.series : [];
        if (series.length === 0) {
            return null;
        }

        const isMulti = data.multiSeries === true && series.length > 1;
        const chartFontFamily = resolveAnalysisChartFontFamily();
        const categoryAxisTitle =
            typeof data.xAxisLabel === 'string' && data.xAxisLabel !== ''
                ? data.xAxisLabel
                : undefined;
        const valueAxisTitle =
            typeof data.yAxisLabel === 'string' && data.yAxisLabel !== ''
                ? data.yAxisLabel
                : typeof data.valueLabel === 'string' && data.valueLabel !== ''
                  ? data.valueLabel
                  : undefined;
        const multiSeriesPalette = [
            '#206bc4',
            '#d63939',
            '#74b816',
            '#fab005',
            '#ae3ec9',
            '#15aabf',
            '#fd7e14',
            '#7048e8',
        ];

        return {
            chart: {
                type: 'boxPlot',
                height: resolveAnalysisChartHeight({
                    isMulti,
                    seriesCount: series.length,
                    profile: chartHeightProfile,
                }),
                toolbar: { show: false },
                fontFamily: chartFontFamily,
                zoom: { enabled: false },
                animations: {
                    enabled: true,
                },
            },
            series,
            colors: isMulti ? multiSeriesPalette.slice(0, series.length) : ['#206bc4'],
            plotOptions: {
                boxPlot: isMulti
                    ? {}
                    : {
                          colors: {
                              upper: '#206bc4',
                              lower: '#206bc4',
                          },
                      },
            },
            xaxis: {
                type: 'category',
                title: buildAxisTitleConfig(categoryAxisTitle, { offsetY: 6 }),
                labels: {
                    trim: true,
                    style: {
                        fontFamily: chartFontFamily,
                    },
                },
            },
            yaxis: {
                title: buildAxisTitleConfig(valueAxisTitle, { offsetX: 0 }),
                labels: {
                    formatter: (value) => {
                        const n = typeof value === 'number' ? value : Number(value);
                        return Number.isFinite(n) ? String(Math.round(n)) : '—';
                    },
                    style: {
                        fontFamily: chartFontFamily,
                    },
                },
            },
            legend: { show: isMulti, formatter: escapeLegendText },
            dataLabels: { enabled: false },
            grid: {
                strokeDashArray: 4,
                padding: {
                    top: 8,
                    right: 12,
                    bottom: 8,
                    left: 12,
                },
            },
        };
    }

    const labels = Array.isArray(data.labels) ? data.labels : [];
    if (labels.length === 0) {
        return null;
    }

    const chartType = data.chartType === 'line' ? 'line' : 'bar';
    const isLine = chartType === 'line';
    const horizontal = data.horizontal === true;

    // #1858: a payload with `suppressedLabels` keeps hidden points as null (no bar) and names them in the tooltip.
    // #1859: with several series, each series carries its own `suppressedLabels`.
    // #2996: `absentLabels` does the same for values that do not exist.
    const suppressedLabels = mergeGapLabels(data.suppressedLabels, data.absentLabels);
    const seriesSuppressedLabels = Array.isArray(data.series)
        ? data.series.map((s) => mergeGapLabels(s?.suppressedLabels, s?.absentLabels))
        : [];
    const coerceNumbers = (arr, labelsOfSeries = suppressedLabels) => {
        if (!Array.isArray(arr)) {
            return [];
        }
        return arr.map((v, index) => {
            if (v === null && labelsOfSeries[index]) {
                return null;
            }
            const n = typeof v === 'number' ? v : Number(v);
            return Number.isFinite(n) ? n : 0;
        });
    };

    /** @type {{ name: string, data: number[] }[]} */
    let series;
    if (Array.isArray(data.series) && data.series.length > 0) {
        series = data.series.map((s, seriesIndex) => ({
            name: (s && typeof s.name === 'string' ? s.name : '') || '',
            data: coerceNumbers(s && s.data, seriesSuppressedLabels[seriesIndex] ?? []),
        }));
    } else {
        const values = Array.isArray(data.values)
            ? data.values
            : Array.isArray(data.counts)
              ? data.counts
              : [];
        const valueLabel =
            typeof data.valueLabel === 'string' && data.valueLabel !== ''
                ? data.valueLabel
                : 'Allocations';
        series = [
            {
                name: valueLabel,
                data: coerceNumbers(values),
            },
        ];
    }

    const multi = series.length > 1;
    const percentScale = data.percentScale === true || data.valueFormat === 'percent';
    // Shares within each series (reference comparison, #1346) add up per series, not per bar: never stack them.
    const seriesShare = data.seriesShare === true;
    const barGrouped = data.barGrouped === true && (!percentScale || seriesShare);
    const categoryAxisTitle =
        typeof data.xAxisLabel === 'string' && data.xAxisLabel !== '' ? data.xAxisLabel : undefined;
    const valueAxisTitle =
        typeof data.yAxisLabel === 'string' && data.yAxisLabel !== ''
            ? data.yAxisLabel
            : typeof data.valueLabel === 'string' && data.valueLabel !== ''
              ? data.valueLabel
              : undefined;
    const xAxisTitle = horizontal
        ? buildAxisTitleConfig(valueAxisTitle, { offsetY: 4 })
        : buildAxisTitleConfig(categoryAxisTitle, { offsetY: 6 });
    const yAxisTitle = horizontal
        ? buildAxisTitleConfig(categoryAxisTitle, { offsetX: 0 })
        : buildAxisTitleConfig(valueAxisTitle, { offsetX: 0 });
    const chartHeight = resolveAnalysisChartHeight({
        isMulti: multi,
        seriesCount: series.length,
        horizontal,
        labelCount: labels.length,
        profile: chartHeightProfile,
    });
    const legendBottomSpace = multi ? (series.length > 6 ? 88 : 44) : 0;
    const categoryTitleSpace = !horizontal && categoryAxisTitle ? 22 : 0;
    const valueTitleSpace = !horizontal && valueAxisTitle ? 24 : 0;
    const chartFontFamily = resolveAnalysisChartFontFamily();

    const hasSuppressedPoints =
        suppressedLabels.some(Boolean) ||
        seriesSuppressedLabels.some((labels) => labels.some(Boolean));
    const suppressedLabelAt = (seriesIndex, dataPointIndex) =>
        seriesSuppressedLabels[seriesIndex]?.[dataPointIndex] ||
        suppressedLabels[dataPointIndex] ||
        null;

    const shareOrDash = (val, options) => {
        const n = typeof val === 'number' ? val : Number(val);

        return Number.isFinite(n) ? formatShare(n, undefined, options) : '—';
    };
    const formatPercentValue = (val) => shareOrDash(val);
    const formatPercentTick = (val) => shareOrDash(val, { dropZeroFraction: true });

    const stackedBars =
        !isLine &&
        multi &&
        chartType === 'bar' &&
        (data.stacked === true || (percentScale && !seriesShare) || !barGrouped);

    let maxVal = 0;
    if (stackedBars) {
        const n = labels.length;
        for (let i = 0; i < n; i++) {
            let sum = 0;
            for (const s of series) {
                sum += s.data[i] ?? 0;
            }
            if (sum > maxVal) {
                maxVal = sum;
            }
        }
    } else {
        for (const s of series) {
            for (const v of s.data) {
                if (v > maxVal) {
                    maxVal = v;
                }
            }
        }
    }

    const barPlotOptions =
        chartType === 'bar'
            ? {
                  bar: {
                      horizontal,
                      columnWidth: percentScale && stackedBars ? '65%' : '55%',
                      ...(stackedBars
                          ? percentScale
                              ? {
                                    borderRadius: 0,
                                    borderRadiusApplication: 'end',
                                }
                              : {
                                    borderRadius: 2,
                                    borderRadiusApplication: 'end',
                                    // 7.6.1 still reads this. The library default is "all", which rounds both ends.
                                    borderRadiusWhenStacked: 'last',
                                }
                          : {
                                borderRadius: 4,
                                borderRadiusApplication: 'end',
                            }),
                  },
              }
            : {};

    return {
        chart: {
            type: chartType,
            height: chartHeight,
            toolbar: { show: false },
            fontFamily: chartFontFamily,
            zoom: { enabled: false },
            stacked: stackedBars,
            animations: {
                enabled: true,
            },
        },
        title: {
            show: false,
            text: undefined,
        },
        series,
        xaxis: {
            categories: labels,
            title: xAxisTitle,
            labels: {
                show: true,
                rotate: !horizontal && labels.length > 8 ? -45 : 0,
                trim: true,
                style: {
                    fontFamily: chartFontFamily,
                },
            },
            axisBorder: { show: false },
            axisTicks: { show: false },
        },
        yaxis: {
            min: 0,
            max:
                maxVal === 0
                    ? undefined
                    : percentScale
                      ? maxVal <= 100
                          ? 100
                          : Math.ceil(maxVal * 1.05)
                      : Math.ceil(maxVal * 1.1),
            show: true,
            title: yAxisTitle,
            labels: {
                show: true,
                formatter: percentScale ? formatPercentTick : undefined,
                style: {
                    fontFamily: chartFontFamily,
                },
            },
            axisBorder: { show: false },
            axisTicks: { show: true },
        },
        plotOptions: barPlotOptions,
        ...(isLine
            ? {
                  // A value between two gaps has no line and would stay invisible (#2996).
                  markers: lineMarkers(labels.length, {
                      strokeWidth: 0,
                      discrete: isolatedPointMarkers(
                          series,
                          series.map((_entry, index) =>
                              multi
                                  ? MULTI_SERIES_COLORS[index % MULTI_SERIES_COLORS.length]
                                  : MULTI_SERIES_COLORS[0],
                          ),
                      ),
                  }),
              }
            : {}),
        stroke: isLine
            ? {
                  curve: 'straight',
                  width: 3,
                  lineCap: 'round',
              }
            : percentScale && stackedBars
              ? {
                    show: true,
                    width: 1,
                    colors: [colors.surface],
                }
              : {},
        ...(multi
            ? {
                  colors: MULTI_SERIES_COLORS.slice(0, series.length),
              }
            : isLine && !multi
              ? {
                    colors: ['#206bc4'],
                }
              : {}),
        dataLabels: { enabled: false },
        grid: {
            strokeDashArray: 4,
            padding: {
                top: 8,
                right: 12,
                bottom: 8 + legendBottomSpace + categoryTitleSpace,
                left: 12 + valueTitleSpace,
            },
        },
        tooltip: {
            shared: true,
            intersect: false,
            x: { formatter: categoryTooltipTitle(labels, escapeTooltipTitle) },
            y: {
                title: { formatter: escapeTooltipSeriesName },
                ...(hasSuppressedPoints
                    ? {
                          formatter: (value, { seriesIndex, dataPointIndex } = {}) =>
                              suppressedLabelAt(seriesIndex, dataPointIndex) ??
                              (percentScale
                                  ? formatPercentValue(value)
                                  : value === null
                                    ? ''
                                    : value),
                      }
                    : percentScale
                      ? { formatter: formatPercentValue }
                      : {}),
            },
        },
        legend: {
            show: multi,
            formatter: escapeLegendText,
            position: 'bottom',
            fontSize: '12px',
            fontFamily: chartFontFamily,
            markers: { width: 8, height: 8, radius: 2 },
            ...(multi && series.length > 6
                ? {
                      height: 96,
                      offsetY: 4,
                  }
                : {}),
        },
    };
}

/**
 * @param {Record<string, unknown>} data
 * @param {string} chartTitle
 * @param {Record<string, unknown>} [buildOptions]
 * @returns {import('apexcharts').ApexOptions | null}
 */
export function buildAnalysisChartExportOptions(data, chartTitle, buildOptions = {}) {
    const options = buildAnalysisChartOptions(data, buildOptions);
    if (!options) {
        return null;
    }

    const trimmedTitle = chartTitle.trim();
    const hasTitle = trimmedTitle !== '';
    const baseHeight =
        typeof options.chart?.height === 'number'
            ? options.chart.height
            : getAnalysisChartHeight(false, 1, resolveChartHeightProfile(buildOptions));
    const exportNote = buildOptions.exportNote ?? '';
    const exportHeight = baseHeight + (hasTitle ? 52 : 0) + (exportNote ? 22 : 0);
    const basePadding = options.grid?.padding ?? {};
    const exportLeftPadding = Math.max(basePadding.left ?? 12, 36);

    return {
        ...options,
        chart: {
            ...options.chart,
            height: exportHeight,
            animations: {
                enabled: false,
            },
        },
        grid: {
            ...options.grid,
            padding: {
                ...basePadding,
                left: exportLeftPadding,
                ...(hasTitle
                    ? {
                          top: (basePadding.top ?? 8) + 8,
                      }
                    : {}),
            },
        },
        ...(hasTitle
            ? {
                  title: {
                      show: true,
                      text: trimmedTitle,
                      align: 'center',
                      margin: exportNote ? 6 : 18,
                      style: {
                          fontFamily: resolveAnalysisChartFontFamily(),
                          fontSize: '16px',
                          fontWeight: 600,
                          color: '#1e293b',
                      },
                  },
              }
            : {}),
        ...(exportNote
            ? {
                  subtitle: {
                      text: exportNote,
                      align: 'center',
                      margin: 14,
                      style: {
                          fontFamily: resolveAnalysisChartFontFamily(),
                          fontSize: '12px',
                          fontWeight: 400,
                          color: '#475569',
                      },
                  },
              }
            : {}),
    };
}
