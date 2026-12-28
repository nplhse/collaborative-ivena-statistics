/**
 * ApexCharts heatmaps render the first series at the bottom of the y-axis.
 * Reverse bucket order so chronological buckets read top-to-bottom (morning → night).
 *
 * A cell without a value that may be shown is null in the matrix (#2996). ApexCharts gives null the colour of 0. NaN
 * is in no colour range, so the cell gets the base colour of the chart (`colors`), which has to be `hiddenCell`.
 */
export function buildHeatmapSeries(columnLabels, rowLabels, matrix) {
    const columnCount = columnLabels.length;

    return [...columnLabels].reverse().map((_colLabel, visualIndex) => {
        const colIndex = columnCount - 1 - visualIndex;
        const colLabel = columnLabels[colIndex];

        return {
            name: colLabel,
            data: rowLabels.map((rowLabel, rowIndex) => ({
                x: rowLabel,
                y: matrix[rowIndex]?.[colIndex] ?? Number.NaN,
            })),
        };
    });
}

export function heatmapColumnIndexFromSeriesIndex(seriesIndex, columnCount) {
    return columnCount - 1 - seriesIndex;
}

/**
 * Shows the legend entry for cells without a value only when the drawn matrix has such cells (#2996).
 *
 * @param {Element} chartElement element the heatmap is drawn into; the legend is its sibling
 * @param {(number | null)[][]} matrix
 */
export function toggleHiddenCellLegend(chartElement, matrix) {
    const legend = chartElement.parentElement?.querySelector('[data-heatmap-hidden-legend]');
    if (legend) {
        legend.hidden = !matrix.flat().includes(null);
    }
}
