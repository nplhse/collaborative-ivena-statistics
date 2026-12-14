// Tests of the bar options of the grouped comparison charts (#2393). Run with `npm run test:js`.
import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import { groupedBarPlotOptions } from '../../../assets/lib/grouped-bar-plot-options.js';

describe('groupedBarPlotOptions', () => {
    it('leaves the horizontal-only options out for vertical bars, so ApexCharts draws them (#2393)', () => {
        const options = groupedBarPlotOptions({ horizontal: false, barHeight: '80%' });

        assert.deepEqual(options, { horizontal: false, columnWidth: '55%' });
        assert.equal('borderRadius' in options, false);
        assert.equal('barHeight' in options, false);
    });

    it('rounds horizontal bars and uses the given bar height or 70 %', () => {
        assert.deepEqual(groupedBarPlotOptions({ horizontal: true, barHeight: '80%' }), {
            horizontal: true,
            columnWidth: '55%',
            barHeight: '80%',
            borderRadius: 3,
        });
        assert.equal(groupedBarPlotOptions({ horizontal: true }).barHeight, '70%');
    });
});
