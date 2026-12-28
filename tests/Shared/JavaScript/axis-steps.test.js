// Round steps of value axes (#3452). Run with `npm run test:js`.
import assert from 'node:assert/strict';
import { afterEach, describe, it } from 'node:test';

import { roundAxis, roundStep } from '../../../assets/lib/axis-steps.js';
import { buildAnalysisChartOptions } from '../../../assets/lib/build-analysis-chart-options.js';
import { ratioYAxisRange } from '../../../assets/lib/build-closure-course-chart-options.js';

describe('round axis steps', () => {
    it('takes the next round step', () => {
        assert.deepEqual(
            [0.3, 1, 1.4, 2.1, 21, 26, 929].map(roundStep),
            [0.5, 1, 2, 5, 25, 50, 1000],
        );
    });

    it('ends the axis at the first step above the largest value', () => {
        assert.deepEqual(roundAxis(3377, 5), { min: 0, max: 4000, tickAmount: 4 });
        assert.deepEqual(roundAxis(0.5, 5), { min: 0, max: 0.5, tickAmount: 5 });
    });
});

describe('ratio axis of the closure charts', () => {
    const axis = (value) => ratioYAxisRange([{ data: [value] }]);

    it('has a line at 100 % and round steps', () => {
        // 90 and 130 per cent, each with a tenth of space above.
        assert.deepEqual(axis(90), { min: 0, max: 120, tickAmount: 6 });
        assert.deepEqual(axis(130), { min: 0, max: 150, tickAmount: 6 });
    });
});

describe('count axis of an analysis chart', () => {
    afterEach(() => delete globalThis.document);

    for (const [lang, expected] of [
        ['en', '2,500'],
        ['de', '2.500'],
    ]) {
        it(`writes the numbers by the language of the page in ${lang}`, () => {
            globalThis.document = { documentElement: { lang } };
            const { yaxis } = buildAnalysisChartOptions({
                chartType: 'bar',
                labels: ['20–30'],
                series: [{ name: 'Cases', data: [2267] }],
            });

            assert.equal(yaxis.labels.formatter(2500), expected);
        });
    }
});
