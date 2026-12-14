import { escapeHtml } from '../js/geo-map/escapeHtml.js';

// ApexCharts writes the tooltip title, the series names in the tooltip and the legend texts as markup, while axis
// labels are plain SVG text. Category and series labels can be free text such as hospital names, so the option
// builders escape them only where they become markup.

/**
 * `tooltip.x.formatter`: the category shown as tooltip title.
 *
 * @param {unknown} value
 * @returns {string}
 */
export function escapeTooltipTitle(value) {
    return escapeHtml(value ?? '');
}

/**
 * `tooltip.y.title.formatter`: the series name in front of a tooltip value, as in the ApexCharts default.
 *
 * @param {unknown} seriesName
 * @returns {string}
 */
export function escapeTooltipSeriesName(seriesName) {
    return seriesName ? `${escapeHtml(seriesName)}: ` : '';
}

/**
 * `legend.formatter`: the series name in the legend.
 *
 * @param {unknown} seriesName
 * @returns {string}
 */
export function escapeLegendText(seriesName) {
    return escapeHtml(seriesName ?? '');
}
