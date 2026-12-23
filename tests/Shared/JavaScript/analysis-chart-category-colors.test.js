// The urgency has the same colour in every chart (#2995). Run with `npm run test:js`.
import assert from 'node:assert/strict';
import { afterEach, beforeEach, describe, it } from 'node:test';
import { buildAnalysisChartOptions } from '../../../assets/lib/build-analysis-chart-options.js';
import {
    barSeriesEntries,
    volumeAssignmentChartColors,
} from '../../../assets/lib/build-closure-course-chart-options.js';
import { removeCategoryTokens, stubCategoryTokens } from './category-tokens.js';

const RED = 'rgb(200, 0, 0)';
const YELLOW = 'rgb(240, 160, 0)';
const YELLOW_OUTLINE = 'rgb(130, 80, 0)';
const GREEN = 'rgb(0, 130, 0)';

// Without urgency 1, so that a colour by position would differ.
const series = [
    { name: 'SK2', colorKey: 'urgency-2', data: [4, 5] },
    { name: 'SK3', colorKey: 'urgency-3', data: [6, 7] },
];

describe('category colours of the analysis chart', () => {
    beforeEach(() => stubCategoryTokens());
    afterEach(() => removeCategoryTokens());

    it('colours bars by category and outlines yellow', () => {
        const options = buildAnalysisChartOptions({
            chartType: 'bar',
            barGrouped: true,
            labels: ['A', 'B'],
            series,
        });

        assert.deepEqual(options.colors, [YELLOW, GREEN]);
        assert.deepEqual(options.stroke.colors, [YELLOW_OUTLINE, GREEN]);
        assert.equal(options.fill.opacity, 1);
    });

    it('marks the points of the yellow line only', () => {
        const options = buildAnalysisChartOptions({
            chartType: 'line',
            labels: ['A', 'B'],
            series,
        });

        assert.deepEqual(options.colors, [YELLOW, GREEN]);
        assert.deepEqual(options.markers.size, [4, 0]);
        assert.deepEqual(options.markers.strokeColors, [YELLOW_OUTLINE, GREEN]);
    });

    it('colours each bar when the rows are the categories', () => {
        const options = buildAnalysisChartOptions({
            chartType: 'bar',
            labels: ['SK3', 'SK1'],
            values: [7, 3],
            colorKeys: ['urgency-3', 'urgency-1'],
        });

        assert.equal(options.plotOptions.bar.distributed, true);
        assert.deepEqual(options.colors, [GREEN, RED]);
        assert.equal(options.tooltip.marker.show, false);
    });

    it('colours box plots by series and by row', () => {
        const point = (x) => ({ x, y: [1, 2, 3, 4, 5] });
        const multi = buildAnalysisChartOptions({
            chartType: 'boxPlot',
            multiSeries: true,
            series: series.map((entry) => ({ ...entry, data: [point('A')] })),
        });
        const rows = buildAnalysisChartOptions({
            chartType: 'boxPlot',
            series: [{ name: 'Time', data: [point('SK1'), point('SK2')] }],
            colorKeys: ['urgency-1', 'urgency-2'],
        });

        assert.deepEqual(multi.plotOptions.boxPlot.colors, {
            upper: [YELLOW, GREEN],
            lower: [YELLOW, GREEN],
        });
        assert.deepEqual(
            rows.series[0].data.map((entry) => entry.fillColor),
            [RED, YELLOW],
        );
    });

    it('keeps the palette by position for other dimensions', () => {
        const options = buildAnalysisChartOptions({
            chartType: 'bar',
            labels: ['A'],
            series: [
                { name: 'Male', data: [1] },
                { name: 'Female', data: [2] },
            ],
        });

        assert.deepEqual(options.colors, ['#206bc4', '#d63939']);
        assert.deepEqual(options.stroke, {});
        assert.equal(options.fill, undefined);
    });

    it('uses the same colours in the closure course', () => {
        const entries = barSeriesEntries({ sk1: [1], sk2: [1], sk3: [1] }, {});

        assert.deepEqual(volumeAssignmentChartColors(entries).slice(2), [RED, YELLOW, GREEN]);
    });
});
