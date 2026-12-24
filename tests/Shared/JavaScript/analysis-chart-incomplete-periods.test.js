// Incomplete periods of a time axis in Analysis Explorer charts (#2997). Run with `npm run test:js`.
import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import { buildAnalysisChartOptions } from '../../../assets/lib/build-analysis-chart-options.js';

const data = {
    chartType: 'line',
    labels: ['Jan 2024', 'Feb 2024', 'Mar 2024'],
    values: [4, null, 2],
    absentLabels: [null, 'not available', null],
    incomplete: [false, false, true],
    incompleteLabel: 'incomplete',
};

describe('analysis explorer charts: incomplete periods', () => {
    it('marks the point with one hollow marker', () => {
        const markers = buildAnalysisChartOptions(data).markers.discrete;

        assert.deepEqual(
            markers.map((marker) => [marker.dataPointIndex, marker.fillColor]),
            [
                [0, '#206bc4'],
                [2, '#ffffff'],
            ],
        );
    });

    it('names the mark in the tooltip title', () => {
        const title = buildAnalysisChartOptions({ ...data, chartType: 'bar' }).tooltip.x.formatter;

        assert.equal(title(null, { dataPointIndex: 2 }), 'Mar 2024 (incomplete)');
        assert.equal(title(null, { dataPointIndex: 0 }), 'Jan 2024');
    });
});
