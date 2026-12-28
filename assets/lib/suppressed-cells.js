import { formatCount } from './format-number.js';

/**
 * Hidden cells of cross-hospital charts (#1858): the payload carries null instead of the count and, in a parallel
 * list, the text to show ("< 10", "< 3 hospitals").
 */

/**
 * Tooltip text of one point: the hidden text when there is one, otherwise the rounded value.
 */
export function pointTooltip(value, suppressedLabel) {
    if (suppressedLabel) {
        return suppressedLabel;
    }

    return value === null || value === undefined ? '' : formatCount(value);
}
