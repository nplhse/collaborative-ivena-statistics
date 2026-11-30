/**
 * Hidden cells of cross-hospital charts (#1858): the payload carries null instead of the count and, in a parallel
 * list, the text to show ("< 10", "< 3 hospitals").
 */

/**
 * Moving average over the shown points only; a window without any shown point stays empty.
 */
export function movingAverageSkippingHidden(values, windowSize) {
    return values.map((_, index) => {
        const start = Math.max(0, index - windowSize + 1);
        const shown = values
            .slice(start, index + 1)
            .filter((value) => value !== null && value !== undefined);
        if (!shown.length) {
            return null;
        }

        return Math.round(shown.reduce((total, value) => total + value, 0) / shown.length);
    });
}

/**
 * Tooltip text of one point: the hidden text when there is one, otherwise the rounded value.
 */
export function pointTooltip(value, suppressedLabel) {
    if (suppressedLabel) {
        return suppressedLabel;
    }

    return value === null || value === undefined ? '' : Math.round(value).toString();
}
