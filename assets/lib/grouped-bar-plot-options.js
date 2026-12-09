/**
 * `plotOptions.bar` of the grouped bar charts on Benchmarking and Insights compare.
 *
 * Options that only horizontal bars use are left out for vertical bars instead of being set to `undefined`:
 * ApexCharts reads `borderRadius: undefined` as a value, not as "use the default", and then draws every vertical
 * bar with zero size (#2393).
 *
 * @param {{horizontal?: boolean, barHeight?: string}} options
 * @returns {object}
 */
export function groupedBarPlotOptions({ horizontal = false, barHeight } = {}) {
    if (!horizontal) {
        return { horizontal: false, columnWidth: '55%' };
    }

    return {
        horizontal: true,
        columnWidth: '55%',
        barHeight: barHeight ?? '70%',
        borderRadius: 3,
    };
}
