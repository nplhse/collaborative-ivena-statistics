/**
 * Which ApexCharts instance is drawn in which element, so a chart card's download action can export the chart
 * a page controller rendered (#2356). Controllers register every chart they render; a re-render replaces the entry.
 */

const charts = new WeakMap();

export const EXPORTABLE_ATTRIBUTE = 'data-chart-exportable';

/** Bubbles from the chart element whenever its chart is registered or removed, so a download action can show or hide. */
export const EXPORTABLE_CHANGED_EVENT = 'chart-export:changed';

function notify(element) {
    element.dispatchEvent?.(new CustomEvent(EXPORTABLE_CHANGED_EVENT, { bubbles: true }));
}

/**
 * @param {Element} element the element the chart was rendered into
 * @param {object} chart the ApexCharts instance
 */
export function registerExportableChart(element, chart) {
    charts.set(element, chart);
    element.setAttribute(EXPORTABLE_ATTRIBUTE, '');
    notify(element);
}

/**
 * The chart in `element` was destroyed and nothing replaced it (for example no data after a mode switch).
 *
 * @param {Element} element
 */
export function unregisterExportableChart(element) {
    charts.delete(element);
    element.removeAttribute(EXPORTABLE_ATTRIBUTE);
    notify(element);
}

/**
 * The first chart rendered inside `root` (or into `root` itself), or null.
 *
 * @param {Element} root
 * @returns {object|null}
 */
export function exportableChartIn(root) {
    const candidates = root.hasAttribute(EXPORTABLE_ATTRIBUTE)
        ? [root]
        : Array.from(root.querySelectorAll(`[${EXPORTABLE_ATTRIBUTE}]`));
    for (const element of candidates) {
        const chart = charts.get(element);
        if (chart) {
            return chart;
        }
    }

    return null;
}
