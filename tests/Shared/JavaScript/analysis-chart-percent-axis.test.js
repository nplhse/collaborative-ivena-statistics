// Tests of the value axis of stacked percent bars (#3185). Run with `npm run test:js`.
import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import { buildAnalysisChartOptions } from '../../../assets/lib/build-analysis-chart-options.js';

const axisMax = (...shares) =>
    buildAnalysisChartOptions({
        chartType: 'bar',
        labels: ['20–30 min'],
        series: shares.map((share, index) => ({ name: `Series ${index}`, data: [share] })),
        stacked: true,
        percentScale: true,
    }).yaxis.max;

describe('analysis chart: axis of stacked percent bars', () => {
    it('ends at 100 % when unrounded shares add up to slightly more', () => {
        // 109, 110 and 109 of 328 cases: the sum is 100.00000000000001.
        assert.equal(axisMax((109 * 100) / 328, (110 * 100) / 328, (109 * 100) / 328), 100);
    });

    it('goes above 100 % when stacked rates add up to more', () => {
        assert.equal(axisMax(70, 50), 126);
    });
});
