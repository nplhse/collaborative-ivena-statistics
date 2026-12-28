import { isDarkTheme } from './chart-theme.js';

/**
 * Data colours that depend on the colour scheme (#1278).
 *
 * Axis text, grid lines, cell borders and tooltips are themed globally in
 * `assets/styles/charts.css`. The values here are the few colours ApexCharts needs as plain colour
 * values in its options (heatmap ranges, series colours, bar strokes), where CSS variables and
 * light-dark() do not work. Light values are the ones the charts used before.
 *
 * `emptyCell` is a heatmap cell with the value 0, `hiddenCell` a cell without a value that may be shown (#2996).
 * `.heatmap-hidden-swatch` in charts.css shows `hiddenCell` in the legend.
 *
 * `muchLower` to `muchHigher` show a difference between two sides (#3460): orange is lower, blue is higher.
 * `@Statistics/_heatmap_difference_legend.html.twig` shows them.
 *
 * @typedef {{ emptyCell: string, hiddenCell: string, neutralSeries: string, surface: string, muchLower: string, lower: string, aboutEqual: string, higher: string, muchHigher: string }} ChartColors
 */

/** @type {Readonly<ChartColors>} */
export const LIGHT_CHART_COLORS = Object.freeze({
    emptyCell: '#f1f5f9',
    hiddenCell: '#bfc5cb',
    neutralSeries: '#495057',
    surface: '#ffffff',
    muchLower: '#f0a868',
    lower: '#fae0c8',
    aboutEqual: '#eef1f4',
    higher: '#bcd7f5',
    muchHigher: '#5b9bdc',
});

/** @type {Readonly<ChartColors>} */
export const DARK_CHART_COLORS = Object.freeze({
    emptyCell: '#333333',
    hiddenCell: '#6b6b6b',
    neutralSeries: '#adb5bd',
    surface: '#262626',
    muchLower: '#a8692f',
    lower: '#5e432c',
    aboutEqual: '#333638',
    higher: '#2c4a6b',
    muchHigher: '#3f7fc0',
});

/**
 * @param {Element} element the chart element or one of its ancestors
 * @returns {Readonly<ChartColors>}
 */
export function chartColors(element) {
    return isDarkTheme(element) ? DARK_CHART_COLORS : LIGHT_CHART_COLORS;
}

/**
 * ApexCharts does not apply its opacity to `oklch()` colours, so they are converted.
 *
 * @param {string} color any CSS colour
 * @returns {string} the colour as `rgb(…)`
 */
function toRgb(color) {
    const canvas = document.createElement('canvas');
    canvas.width = 1;
    canvas.height = 1;
    const context = canvas.getContext('2d', { willReadFrequently: true });
    context.fillStyle = color;
    context.fillRect(0, 0, 1, 1);
    const [red, green, blue] = context.getImageData(0, 0, 1, 1).data;

    return `rgb(${red}, ${green}, ${blue})`;
}

/**
 * @param {string} name for example `--app-urgency-1`
 * @returns {string | null} null when the stylesheet does not define the token
 */
function tokenColor(name) {
    if (getComputedStyle(document.documentElement).getPropertyValue(name).trim() === '') {
        return null;
    }
    // Only a used property gives the resolved colour; the token itself is returned as text.
    const probe = document.createElement('span');
    probe.style.color = `var(${name})`;
    document.body.appendChild(probe);
    const color = getComputedStyle(probe).color;
    probe.remove();

    return toRgb(color);
}

/**
 * Colour of a clinical category (#2995), read from `assets/styles/domain-colours.css`. A category without a token is
 * neutral, so that it never looks like another one.
 *
 * @param {string} key for example `urgency-1`
 * @returns {{ fill: string, outline: string | null }} `outline` when the fill alone has too little contrast
 */
export function categoryColor(key) {
    return {
        fill: tokenColor(`--app-${key}`) ?? LIGHT_CHART_COLORS.neutralSeries,
        outline: tokenColor(`--app-${key}-outline`),
    };
}
