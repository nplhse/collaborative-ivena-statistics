// Category and series labels (for example hospital names) are shown as text in chart tooltips and legends,
// and stay unescaped for the SVG axis labels (#2514). Run with `npm run test:js`.
import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import { buildAnalysisChartOptions } from '../../../assets/lib/build-analysis-chart-options.js';
import { buildAnalysisHeatmapOptions } from '../../../assets/lib/build-analysis-heatmap-options.js';

const NAME = '<b>St. Anna & Co</b>';
const ESCAPED = '&lt;b&gt;St. Anna &amp; Co&lt;/b&gt;';

describe('analysis explorer charts: label escaping', () => {
    it('escapes a category in the tooltip title but keeps the axis category as it is', () => {
        const options = buildAnalysisChartOptions({
            chartType: 'bar',
            labels: [NAME, 'Klinikum Nord'],
            values: [12, 15],
        });

        assert.deepEqual(options.xaxis.categories, [NAME, 'Klinikum Nord']);
        assert.equal(options.tooltip.x.formatter(NAME), ESCAPED);
        assert.equal(options.tooltip.x.formatter('Klinikum Nord'), 'Klinikum Nord');
    });

    it('escapes a series name in the tooltip and in the legend', () => {
        const options = buildAnalysisChartOptions({
            chartType: 'bar',
            labels: ['Jan', 'Feb'],
            series: [
                { name: NAME, data: [1, 2] },
                { name: 'Klinikum Nord', data: [3, 4] },
            ],
        });

        assert.equal(options.series[0].name, NAME);
        assert.equal(options.tooltip.y.title.formatter(NAME), `${ESCAPED}: `);
        assert.equal(options.tooltip.y.title.formatter(''), '');
        assert.equal(options.legend.formatter(NAME), ESCAPED);
    });

    it('keeps the value formatter of a percent chart next to the escaped series name', () => {
        const options = buildAnalysisChartOptions({
            chartType: 'bar',
            labels: [NAME],
            values: [40],
            percentScale: true,
        });

        assert.equal(options.tooltip.y.formatter(40), '40.0%');
        assert.equal(options.tooltip.y.title.formatter(NAME), `${ESCAPED}: `);
    });

    it('escapes series names in the legend of a box plot with several series', () => {
        const options = buildAnalysisChartOptions({
            chartType: 'boxPlot',
            multiSeries: true,
            series: [
                { name: NAME, type: 'boxPlot', data: [{ x: 'A', y: [1, 2, 3, 4, 5] }] },
                { name: 'Klinikum Nord', type: 'boxPlot', data: [{ x: 'A', y: [1, 2, 3, 4, 5] }] },
            ],
        });

        assert.equal(options.legend.formatter(NAME), ESCAPED);
    });

    it('shows the longer text of a label only in the tooltip and escapes it', () => {
        const tooltipLabels = { SK1: 'SK1 (Notfallversorgung)', SK2: '<b>SK2</b>' };
        const byRow = buildAnalysisChartOptions({
            chartType: 'bar',
            labels: ['SK1', 'SK2', 'constructor'],
            values: [1, 2, 3],
            tooltipLabels,
        });
        const byColumn = buildAnalysisChartOptions({
            chartType: 'line',
            labels: ['Jan'],
            series: [
                { name: 'SK1', data: [null], suppressedLabels: ['hidden'] },
                { name: 'SK2', data: [2] },
            ],
            tooltipLabels,
        });
        const heatmap = buildAnalysisHeatmapOptions({
            rowLabels: ['SK1'],
            columnLabels: ['Day'],
            matrix: [[12]],
            tooltipLabels,
        });

        assert.deepEqual(byRow.xaxis.categories, ['SK1', 'SK2', 'constructor']);
        const title = (index) => byRow.tooltip.x.formatter(index + 1, { dataPointIndex: index });
        assert.equal(title(0), 'SK1 (Notfallversorgung)');
        assert.equal(title(1), '&lt;b&gt;SK2&lt;/b&gt;');
        assert.equal(title(2), 'constructor');
        assert.equal(byColumn.legend.formatter('SK1'), 'SK1');
        assert.equal(byColumn.tooltip.y.title.formatter('SK1'), 'SK1 (Notfallversorgung): ');
        assert.equal(
            byColumn.tooltip.y.formatter(null, { seriesIndex: 0, dataPointIndex: 0 }),
            'hidden',
        );
        assert.equal(heatmap.series[0].data[0].x, 'SK1');
        assert.equal(heatmap.tooltip.x.show, true);
        assert.equal(heatmap.tooltip.x.formatter('SK1'), 'SK1 (Notfallversorgung)');
        assert.equal(heatmap.tooltip.y.title.formatter('SK1'), 'SK1 (Notfallversorgung): ');
    });

    it('escapes row and column labels in the heatmap tooltip', () => {
        const options = buildAnalysisHeatmapOptions({
            rowLabels: [NAME],
            columnLabels: ['Day'],
            matrix: [[12]],
        });

        assert.equal(options.series[0].data[0].x, NAME);
        assert.equal(options.tooltip.x.formatter(NAME), ESCAPED);
        assert.equal(options.tooltip.y.title.formatter(NAME), `${ESCAPED}: `);
    });
});
