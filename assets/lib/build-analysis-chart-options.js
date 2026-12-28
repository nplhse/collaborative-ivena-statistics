import { boxPlotTooltip } from './box-plot-tooltip.js';
import { categoryColor, LIGHT_CHART_COLORS } from './chart-colors.js';
import { isolatedPointMarkers, lineMarkers } from './chart-markers.js';
import { buildAnalysisHeatmapOptions } from './build-analysis-heatmap-options.js';
import { ANALYSIS_CHART_HEIGHT_PROFILE_EXPLORER } from './analysis-chart-height-profile.js';
import {
    escapeLegendText,
    escapeTooltipSeriesName,
    escapeTooltipTitle,
    tooltipLabelLookup,
} from './escaped-chart-labels.js';
import { mergeGapLabels } from './gap-labels.js';
import { categoryTooltipTitle } from './chart-tooltip-title.js';
import { roundAxis } from './axis-steps.js';
import { formatCount, formatDecimal, formatShare } from './format-number.js';
import { partialPointMarkers } from './time-series-levels.js';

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
 * One colour per series: the colour of its category when the server names one (`colorKey`, #2995), else by position.
 *
 * @param {{ colorKey?: string }[]} series
 * @returns {{ fill: string, outline: string | null }[]}
 */
function seriesPalette(series) {
    return series.map((entry, index) =>
        entry?.colorKey
            ? categoryColor(entry.colorKey)
            : { fill: MULTI_SERIES_COLORS[index % MULTI_SERIES_COLORS.length], outline: null },
    );
}

/** Unrounded shares of one bar can add up to 100.00000000000001 (#3185). */
const PERCENT_SUM_TOLERANCE = 1e-6;

/** ApexCharts draws at 85 % by default. Category colours keep the tone and contrast they have in the bars and badges. */
const SOLID_FILL = { fill: { opacity: 1 } };

const DEFAULT_BAR_COLOR = '#008FFB';
const DEFAULT_BAR_OPACITY = 0.85;

/**
 * @param {string} color `#rrggbb` or `rgb(…)`
 * @returns {number[]}
 */
function colorChannels(color) {
    return color.startsWith('#')
        ? [1, 3, 5].map((start) => parseInt(color.slice(start, start + 2), 16))
        : color.match(/\d+/g).map(Number);
}

/**
 * Options for bars of which some stand for an incomplete period (#3303): these have an outline and a pale fill.
 *
 * ApexCharts takes the outline per series, not per bar. So every bar gets one in its own colour, and the fill has to be
 * solid: a transparent one would make the outline of the complete bars visible. The colours are mixed with the surface
 * instead, which gives the complete bars the tone they have in charts without a mark.
 *
 * @param {{ name: string, data: (number|null)[] }[]} series
 * @param {boolean[]} incomplete parallel to `labels`
 * @param {string[]} labels
 * @param {{ fill: string, outline: string | null }[]} palette
 * @param {string | null} surface colour behind the bars, null when the colours are already drawn solid
 */
function incompleteBarOptions(series, incomplete, labels, palette, surface) {
    const tones = palette.map(({ fill }) => {
        const back = surface === null ? null : colorChannels(surface);
        const channels = colorChannels(fill).map((channel, index) =>
            back === null
                ? channel
                : Math.round(
                      channel * DEFAULT_BAR_OPACITY + back[index] * (1 - DEFAULT_BAR_OPACITY),
                  ),
        );

        return channels.join(', ');
    });

    return {
        series: series.map((entry, seriesIndex) => ({
            ...entry,
            data: entry.data.map((value, index) => ({
                x: labels[index],
                y: value,
                ...(incomplete[index] ? { fillColor: `rgba(${tones[seriesIndex]}, 0.15)` } : {}),
            })),
        })),
        colors: tones.map((tone) => `rgb(${tone})`),
        stroke: {
            show: true,
            width: 2,
            colors: palette.map(({ outline }, index) => outline ?? `rgb(${tones[index]})`),
        },
        ...SOLID_FILL,
    };
}

/** `.hidden-value-swatch` in charts.css shows it in the legend. It has enough contrast on the light and the dark surface. */
const HIDDEN_BAR_COLOR = '#8a94a3';

/**
 * Marks the place of a hidden bar with a flat line on the zero line (#3311), so that it does not look like a zero. The
 * line always has the same size: it says nothing about the value.
 *
 * @param {{ name: string, data: (number|null|{ x: string, y: number|null, fillColor?: string })[] }[]} series
 * @param {string[]} labels
 * @param {boolean} horizontal
 * @param {(seriesIndex: number, dataPointIndex: number) => boolean} isHidden
 */
export function withHiddenBarMarks(series, labels, horizontal, isHidden) {
    const mark = {
        name: '',
        value: 0,
        strokeColor: HIDDEN_BAR_COLOR,
        [horizontal ? 'strokeWidth' : 'strokeHeight']: 6,
    };

    return series.map((entry, seriesIndex) => ({
        ...entry,
        data: entry.data.map((point, index) => ({
            ...(point !== null && typeof point === 'object'
                ? point
                : { x: labels[index], y: point }),
            ...(isHidden(seriesIndex, index) ? { goals: [mark] } : {}),
        })),
    }));
}

/**
 * @param {{ colorKey?: string }[]} [series]
 * @returns {boolean}
 */
function hasCategoryColors(series) {
    return (series ?? []).some((entry) => entry?.colorKey);
}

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
        const fills = seriesPalette(series).map((color) => color.fill);
        const rowColorKeys = !isMulti && Array.isArray(data.colorKeys) ? data.colorKeys : [];
        const coloredSeries =
            rowColorKeys.length > 0
                ? series.map((entry) => ({
                      ...entry,
                      data: entry.data.map((point, index) => ({
                          ...point,
                          fillColor: categoryColor(rowColorKeys[index]).fill,
                      })),
                  }))
                : series;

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
            series: coloredSeries,
            colors: fills,
            ...(rowColorKeys.length > 0 || hasCategoryColors(series) ? SOLID_FILL : {}),
            // One colour per series, the same as in the legend.
            plotOptions: { boxPlot: { colors: { upper: fills, lower: fills } } },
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
                        return Number.isFinite(n) ? formatCount(n) : '—';
                    },
                    style: {
                        fontFamily: chartFontFamily,
                    },
                },
            },
            legend: { show: isMulti, formatter: escapeLegendText },
            // With `shared`, ApexCharts often passes another series than the one of the hovered box.
            tooltip: { shared: !isMulti, intersect: isMulti, custom: boxPlotTooltip(data) },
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
    const tooltipLabel = tooltipLabelLookup(data.tooltipLabels);
    // Short names for the axis, by label (#3298). The tooltip keeps the full label.
    const axisLabels = new Map(Object.entries(data.axisLabels ?? {}));

    const chartType = data.chartType === 'line' ? 'line' : 'bar';
    const isLine = chartType === 'line';
    const horizontal = data.horizontal === true;
    // The rows are categories with their own colour (#2995): one colour per bar.
    const distributed = !isLine && Array.isArray(data.colorKeys);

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
    let palette = [{ fill: MULTI_SERIES_COLORS[0], outline: null }];
    if (Array.isArray(data.series) && data.series.length > 0) {
        series = data.series.map((s, seriesIndex) => ({
            name: (s && typeof s.name === 'string' ? s.name : '') || '',
            data: coerceNumbers(s && s.data, seriesSuppressedLabels[seriesIndex] ?? []),
        }));
        palette = seriesPalette(data.series);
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
        if (distributed) {
            palette = data.colorKeys.map((key) => categoryColor(key));
        }
    }

    // Periods of a time axis that are not complete (#2997), parallel to `labels`.
    const incomplete = Array.isArray(data.incomplete) ? data.incomplete : [];
    const tooltipTitles = labels.map((label, index) =>
        incomplete[index] ? `${label} (${data.incompleteLabel})` : tooltipLabel(label),
    );

    const multi = series.length > 1;
    const hasOutline = palette.some((color) => color.outline);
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

    // Only hidden values, not the ones that do not exist (`absentLabels`).
    const isHiddenAt = (seriesIndex, dataPointIndex) =>
        Boolean(
            (data.series?.[seriesIndex]?.suppressedLabels ?? data.suppressedLabels)?.[
                dataPointIndex
            ],
        );
    const hasHiddenValues = series.some((_entry, seriesIndex) =>
        labels.some((_label, index) => isHiddenAt(seriesIndex, index)),
    );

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
                      distributed,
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

    const options = {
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
                // A chronological axis (#2997) can have many periods: leave labels out instead of cutting them off.
                ...(data.chronological && !horizontal
                    ? { rotate: 0, trim: false, hideOverlappingLabels: true }
                    : { rotate: !horizontal && labels.length > 8 ? -45 : 0, trim: true }),
                // Short labels are never cut off: ApexCharts turns them when they do not fit side by side.
                ...(axisLabels.size > 0
                    ? {
                          rotate: -45,
                          trim: false,
                          hideOverlappingLabels: false,
                          formatter: (label) => axisLabels.get(label) ?? label,
                      }
                    : {}),
                style: {
                    fontFamily: chartFontFamily,
                },
            },
            axisBorder: { show: false },
            axisTicks: { show: false },
        },
        yaxis: {
            min: 0,
            ...(percentScale && maxVal > 0
                ? maxVal <= 100 + PERCENT_SUM_TOLERANCE
                    ? { max: 100 }
                    : roundAxis(maxVal, 6)
                : { forceNiceScale: true }),
            show: true,
            title: yAxisTitle,
            labels: {
                show: true,
                formatter: percentScale ? formatPercentTick : (value) => formatDecimal(value),
                style: {
                    fontFamily: chartFontFamily,
                },
            },
            axisBorder: { show: false },
            axisTicks: { show: true },
        },
        // ApexCharts turns labels only when they are much too wide, and on a phone they would touch each other before.
        ...(axisLabels.size > 0
            ? {
                  responsive: [
                      {
                          breakpoint: 576,
                          options: { xaxis: { labels: { rotateAlways: true } } },
                      },
                  ],
              }
            : {}),
        plotOptions: barPlotOptions,
        ...(distributed || hasCategoryColors(data.series) ? SOLID_FILL : {}),
        ...(isLine
            ? {
                  // A value between two gaps has no line and would stay invisible (#2996).
                  markers: lineMarkers(labels.length, {
                      // An incomplete period (#2997) gets a hollow marker, also between two gaps.
                      strokeWidth: incomplete.includes(true) ? 2 : 0,
                      discrete: [
                          ...isolatedPointMarkers(
                              series,
                              palette.map((color) => color.fill),
                          ).filter((marker) => !incomplete[marker.dataPointIndex]),
                          ...series.flatMap((entry, seriesIndex) =>
                              partialPointMarkers(
                                  [],
                                  seriesIndex,
                                  palette[seriesIndex].fill,
                                  entry.data.map(
                                      (value, index) =>
                                          value !== null && incomplete[index] === true,
                                  ),
                              ),
                          ),
                      ],
                      // A line of a weak colour gets a marker with an outline on every point (#2995).
                      ...(hasOutline
                          ? {
                                size: palette.map((color) => (color.outline ? 4 : 0)),
                                strokeWidth: 1,
                                strokeColors: palette.map((color) => color.outline ?? color.fill),
                            }
                          : {}),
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
                    colors: hasOutline
                        ? palette.map((color) => color.outline ?? colors.surface)
                        : [colors.surface],
                }
              : hasOutline
                ? {
                      show: true,
                      width: 1,
                      colors: palette.map((color) => color.outline ?? color.fill),
                  }
                : {},
        ...(multi || isLine || distributed ? { colors: palette.map((color) => color.fill) } : {}),
        ...(!isLine && incomplete.includes(true)
            ? incompleteBarOptions(
                  series,
                  incomplete,
                  labels,
                  multi || distributed ? palette : [{ fill: DEFAULT_BAR_COLOR, outline: null }],
                  hasCategoryColors(data.series) ? null : colors.surface,
              )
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
            // With one colour per bar, ApexCharts gives every tooltip the colour of the first bar.
            ...(distributed ? { marker: { show: false } } : {}),
            x: { formatter: categoryTooltipTitle(tooltipTitles, escapeTooltipTitle) },
            y: {
                title: { formatter: (name) => escapeTooltipSeriesName(tooltipLabel(name)) },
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

    // A hidden part of a stacked bar has no place of its own, so only the legend names it.
    if (!isLine && !stackedBars && hasHiddenValues) {
        options.series = withHiddenBarMarks(options.series, labels, horizontal, isHiddenAt);
    }

    return options;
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
