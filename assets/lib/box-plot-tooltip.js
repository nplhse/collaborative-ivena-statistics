import { escapeHtml } from '../js/geo-map/escapeHtml.js';
import { tooltipLabelLookup } from './escaped-chart-labels.js';
import { formatDecimal } from './format-number.js';

/**
 * `tooltip.custom` of a box plot (#3177): the ApexCharts default does not name the category and has English labels.
 *
 * @param {{
 *     series: { name: string, data: { x: string, y: number[] }[] }[],
 *     multiSeries?: boolean,
 *     boxLabels: string[],
 *     tooltipLabels?: Record<string, string>,
 * }} data `boxLabels` names the values of `y`, in the same order from minimum to maximum
 * @returns {(context: { seriesIndex: number, dataPointIndex: number }) => string}
 */
export function boxPlotTooltip(data) {
    const tooltipLabel = tooltipLabelLookup(data.tooltipLabels);

    return ({ seriesIndex, dataPointIndex }) => {
        const series = data.series[seriesIndex];
        const point = series.data[dataPointIndex];
        const title = [point.x, ...(data.multiSeries === true ? [series.name] : [])]
            .map((label) => escapeHtml(tooltipLabel(label)))
            .join(' · ');
        const rows = point.y
            .map(
                (value, index) =>
                    `<div>${escapeHtml(data.boxLabels[index])}: <span class="value">${formatDecimal(value)}</span></div>`,
            )
            .join('');

        // The style of `apexcharts-tooltip-boxPlot` reverses the rows, so the maximum is on top as in the chart.
        return `<div class="apexcharts-tooltip-title">${title}</div><div class="apexcharts-tooltip-box apexcharts-tooltip-boxPlot">${rows}</div>`;
    };
}
