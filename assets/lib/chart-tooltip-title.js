// ApexCharts 8 passes the 1-based point number, not the category, to `tooltip.x.formatter` of line and area charts
// on a category axis (#3032). The title is therefore read from the categories by the point's index.

/**
 * Builds a `tooltip.x.formatter` that shows the category of the hovered point.
 *
 * @param {unknown[]} categories the `xaxis.categories` of the chart
 * @param {(category: unknown) => string} format turns the category into the title text
 * @returns {(value: unknown, context?: { dataPointIndex?: number }) => string}
 */
export function categoryTooltipTitle(categories, format) {
    return (value, { dataPointIndex } = {}) => {
        const category = Number.isInteger(dataPointIndex) ? categories[dataPointIndex] : undefined;

        return format(category ?? value);
    };
}
