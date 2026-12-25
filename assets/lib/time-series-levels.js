/**
 * Data levels of time series points (#2997): `complete`, `partial` or `missing`. A missing point has no value and
 * leaves a gap; a partial point keeps its value and gets a hollow marker and a note in the tooltip.
 */
import { SINGLE_POINT_MARKER_SIZE } from './chart-markers.js';

/** Fixed window of the moving average: three calendar months, or seven days for a day series. */
export function movingAverageWindow(labels) {
    return (labels[0] ?? '').length === 10 ? 7 : 3;
}

/**
 * Moving average over a fixed window. A window with a point without value (a gap or a hidden cell) has no average,
 * and neither have the first points before the window is full.
 */
export function movingAverage(values, windowSize) {
    return values.map((_, index) => {
        if (index < windowSize - 1) {
            return null;
        }
        const window = values.slice(index - windowSize + 1, index + 1);
        if (window.some((value) => value === null || value === undefined)) {
            return null;
        }

        return Math.round(window.reduce((total, value) => total + value, 0) / windowSize);
    });
}

/** True when a point of the window behind each average is partial. */
export function partialWindows(levels, windowSize) {
    return levels.map((_, index) =>
        levels.slice(Math.max(0, index - windowSize + 1), index + 1).includes('partial'),
    );
}

/**
 * Hollow markers on partial points of one series.
 *
 * @returns {{ seriesIndex: number, dataPointIndex: number, size: number, fillColor: string, strokeColor: string }[]}
 */
export function partialPointMarkers(levels, seriesIndex, color, flags = null) {
    const markers = [];
    (flags ?? levels.map((level) => level === 'partial')).forEach((partial, dataPointIndex) => {
        if (partial) {
            markers.push({
                seriesIndex,
                dataPointIndex,
                size: SINGLE_POINT_MARKER_SIZE,
                fillColor: '#ffffff',
                strokeColor: color,
            });
        }
    });

    return markers;
}

/**
 * Tooltip text of a point with its data level: the text for a missing point, or the value with the note for a
 * partial one.
 */
export function levelTooltip(text, level, { missing, partial }) {
    if (level === 'missing') {
        return missing;
    }

    return level === 'partial' && text !== '' ? `${text} (${partial})` : text;
}

/**
 * Runs of missing points as index ranges, both ends included.
 *
 * @param {string[]} levels
 * @returns {{ from: number, to: number }[]}
 */
export function missingRanges(levels) {
    const ranges = [];
    levels.forEach((level, index) => {
        if (level !== 'missing') {
            return;
        }
        const last = ranges.at(-1);
        if (last?.to === index - 1) {
            last.to = index;
        } else {
            ranges.push({ from: index, to: index });
        }
    });

    return ranges;
}

/**
 * Grey areas behind the missing points of a line chart (#3199). ApexCharts places the first category on the left edge
 * and the last one on the right edge. Its own x-axis annotations need two categories for an area, so one missing point
 * would have none. Call it from the chart events `mounted` and `updated`.
 */
export function drawMissingAreas(chart, levels) {
    const { gridWidth, gridHeight } = chart.w.globals;
    const inner = chart.el.querySelector('.apexcharts-inner');
    inner?.querySelectorAll('.chart-missing-area').forEach((area) => area.remove());
    if (!inner || levels.length < 2) {
        return;
    }

    const step = gridWidth / (levels.length - 1);
    for (const { from, to } of missingRanges(levels)) {
        const start = Math.max(0, (from - 0.5) * step);
        const end = Math.min(gridWidth, (to + 0.5) * step);
        const area = document.createElementNS('http://www.w3.org/2000/svg', 'rect');
        area.setAttribute('class', 'chart-missing-area');
        area.setAttribute('x', String(start));
        area.setAttribute('width', String(end - start));
        area.setAttribute('height', String(gridHeight));
        area.setAttribute('fill', '#808080');
        area.setAttribute('fill-opacity', '0.12');
        inner.prepend(area);
    }
}
