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
