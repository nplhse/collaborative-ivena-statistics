// Hidden cells in Analysis Explorer charts (#1859). Run with `npm run test:js`.
import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import { buildAnalysisChartOptions } from '../../../assets/lib/build-analysis-chart-options.js';
import { buildAnalysisHeatmapOptions } from '../../../assets/lib/build-analysis-heatmap-options.js';

describe('analysis explorer charts: hidden cells', () => {
    it('keeps a hidden point of one series as a gap with its own text', () => {
        const options = buildAnalysisChartOptions({
            chartType: 'bar',
            labels: ['Jan', 'Feb'],
            series: [
                { name: 'Male', data: [12, null], suppressedLabels: [null, '< 10'] },
                { name: 'Female', data: [15, 11], suppressedLabels: [null, null] },
            ],
        });

        assert.deepEqual(options.series[0].data, [12, null]);
        assert.deepEqual(options.series[1].data, [15, 11]);
        assert.equal(
            options.tooltip.y.formatter(null, { seriesIndex: 0, dataPointIndex: 1 }),
            '< 10',
        );
        assert.equal(options.tooltip.y.formatter(11, { seriesIndex: 1, dataPointIndex: 1 }), 11);
    });

    it('names hidden points of a percent chart and formats the others as percent', () => {
        const options = buildAnalysisChartOptions({
            chartType: 'bar',
            labels: ['X', 'Y'],
            values: [40, null],
            suppressedLabels: [null, '< 3 hospitals'],
            percentScale: true,
        });

        assert.equal(
            options.tooltip.y.formatter(null, { seriesIndex: 0, dataPointIndex: 1 }),
            '< 3 hospitals',
        );
        assert.equal(
            options.tooltip.y.formatter(40, { seriesIndex: 0, dataPointIndex: 0 }),
            '40.0%',
        );
    });

    it('names a hidden heatmap cell in the tooltip', () => {
        const options = buildAnalysisHeatmapOptions({
            rowLabels: ['Mon', 'Tue'],
            columnLabels: ['Day', 'Night'],
            matrix: [
                [12, null],
                [20, 30],
            ],
            suppressedLabels: [
                [null, '< 10'],
                [null, null],
            ],
        });

        // Apex draws the last column as the first series.
        assert.equal(
            options.tooltip.y.formatter(null, { seriesIndex: 0, dataPointIndex: 0 }),
            '< 10',
        );
        assert.equal(
            options.tooltip.y.formatter(20, { seriesIndex: 1, dataPointIndex: 1 }),
            (20).toLocaleString(),
        );
    });
});
