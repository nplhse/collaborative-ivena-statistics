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

    it('marks the place of a hidden bar, but not a zero or a value that does not exist', () => {
        const markedPlaces = (chart) =>
            buildAnalysisChartOptions({ labels: ['A', 'B', 'C', 'D'], ...chart }).series.map(
                (entry) => entry.data.map((point) => Boolean(point?.goals)),
            );
        const values = [12, 0, null, null];
        const suppressedLabels = [null, null, '< 10', null];
        const absentLabels = [null, null, null, 'n/a'];
        const series = [
            { name: 'Male', data: values, suppressedLabels, absentLabels },
            { name: 'Female', data: [1, 2, 3, 4], suppressedLabels: [null, null, null, null] },
        ];

        assert.deepEqual(
            markedPlaces({ chartType: 'bar', values, suppressedLabels, absentLabels }),
            [[false, false, true, false]],
        );
        assert.deepEqual(markedPlaces({ chartType: 'bar', barGrouped: true, series }), [
            [false, false, true, false],
            [false, false, false, false],
        ]);
        // A part of a stacked bar has no place of its own, and a line already has a gap.
        const noMarks = [
            [false, false, false, false],
            [false, false, false, false],
        ];
        assert.deepEqual(markedPlaces({ chartType: 'bar', stacked: true, series }), noMarks);
        assert.deepEqual(markedPlaces({ chartType: 'line', series }), noMarks);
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

    it('leaves a gap for a value that does not exist and names the reason', () => {
        const bar = buildAnalysisChartOptions({
            chartType: 'bar',
            labels: ['Jan', 'Feb', 'Mar'],
            values: [0, null, null],
            suppressedLabels: [null, '< 10', null],
            absentLabels: [null, null, 'not applicable'],
        });

        assert.deepEqual(
            bar.series[0].data.map((point) => point.y),
            [0, null, null],
        );
        const tooltip = bar.tooltip.y.formatter;
        assert.equal(tooltip(null, { seriesIndex: 0, dataPointIndex: 1 }), '< 10');
        assert.equal(tooltip(null, { seriesIndex: 0, dataPointIndex: 2 }), 'not applicable');

        const heatmap = buildAnalysisHeatmapOptions({
            rowLabels: ['A'],
            columnLabels: ['Day', 'Night'],
            matrix: [[0, null]],
            absentLabels: [[null, 'not applicable']],
        });
        assert.equal(
            heatmap.tooltip.y.formatter(null, { seriesIndex: 0, dataPointIndex: 0 }),
            'not applicable',
        );
    });

    it('marks a value between two gaps of a line chart', () => {
        const options = buildAnalysisChartOptions({
            chartType: 'line',
            labels: ['Jan', 'Feb', 'Mar', 'Apr'],
            values: [null, 0, null, null],
            absentLabels: ['not applicable', null, 'not applicable', 'not applicable'],
        });

        assert.deepEqual(
            options.markers.discrete.map((marker) => marker.dataPointIndex),
            [1],
        );

        const multi = buildAnalysisChartOptions({
            chartType: 'line',
            labels: ['Jan', 'Feb'],
            series: [
                { name: 'A', data: [5, 6] },
                { name: 'B', data: [7, null], absentLabels: [null, 'not applicable'] },
            ],
        });
        assert.deepEqual(
            multi.markers.discrete.map((marker) => [marker.seriesIndex, marker.fillColor]),
            [[1, multi.colors[1]]],
        );
    });
});
