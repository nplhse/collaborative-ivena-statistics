// Short category labels on the axis of a chart (#3298). Run with `npm run test:js`.
import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import { buildAnalysisChartOptions } from '../../../assets/lib/build-analysis-chart-options.js';

describe('short axis labels', () => {
    const options = buildAnalysisChartOptions({
        chartType: 'bar',
        labels: ['Under 10 min', '10–20 min'],
        counts: [3, 5],
        axisLabels: { 'Under 10 min': '<10', '10–20 min': '10–20' },
    });

    it('shows the short label on the axis', () => {
        assert.equal(options.xaxis.labels.formatter('Under 10 min'), '<10');
    });

    it('keeps the full label in the tooltip', () => {
        assert.equal(options.tooltip.x.formatter('<10', { dataPointIndex: 0 }), 'Under 10 min');
    });
});
