// The tooltip of the Explorer box plots names the category and the series (#3177). Run with `npm run test:js`.
import assert from 'node:assert/strict';
import { afterEach, describe, it } from 'node:test';

import { buildAnalysisChartOptions } from '../../../assets/lib/build-analysis-chart-options.js';

const boxLabels = ['Min', 'P25', 'Median', 'P75', 'Max'];

function tooltip(data, seriesIndex = 0, dataPointIndex = 0) {
    const options = buildAnalysisChartOptions({ chartType: 'boxPlot', boxLabels, ...data });
    const html = options.tooltip.custom({ seriesIndex, dataPointIndex });

    return {
        title: html.match(/tooltip-title">(.*?)<\/div>/)[1],
        rows: [...html.matchAll(/<div>([^<]*)<span class="value">(.*?)<\/span>/g)].map(
            ([, label, value]) => label + value,
        ),
    };
}

describe('box plot tooltip', () => {
    afterEach(() => {
        delete globalThis.document;
    });

    it('names the category and the five values of the hovered box', () => {
        const data = {
            series: [
                {
                    name: 'Beds',
                    data: [
                        { x: 'Basic', y: [1, 2, 3, 4, 5] },
                        { x: 'Full', y: [600, 750, 850, 1025.25, 1400] },
                    ],
                },
            ],
        };

        assert.deepEqual(tooltip(data, 0, 1), {
            title: 'Full',
            rows: ['Min: 600', 'P25: 750', 'Median: 850', 'P75: 1,025.3', 'Max: 1,400'],
        });
    });

    it('writes the numbers in the language of the page', () => {
        globalThis.document = { documentElement: { lang: 'de' } };

        const { rows } = tooltip({
            series: [{ name: 'Beds', data: [{ x: 'Full', y: [0, 12.5, 20, 1025.25, 1400] }] }],
        });

        assert.deepEqual(rows, ['Min: 0', 'P25: 12,5', 'Median: 20', 'P75: 1.025,3', 'Max: 1.400']);
    });

    it('names the series of a chart with columns, with the longer text and also when one is left', () => {
        const tooltipLabels = { SK1: 'SK1 (Notfallversorgung)' };
        const box = [{ x: 'Male', y: [1, 2, 3, 4, 5] }];
        const sk1 = { name: 'SK1', data: box };
        const sk2 = { name: 'SK2', data: box };

        const both = { multiSeries: true, series: [sk1, sk2], tooltipLabels };
        assert.equal(tooltip(both, 0).title, 'Male · SK1 (Notfallversorgung)');
        assert.equal(tooltip(both, 1).title, 'Male · SK2');
        assert.equal(
            tooltip({ multiSeries: true, series: [sk1], tooltipLabels }).title,
            'Male · SK1 (Notfallversorgung)',
        );
    });

    it('opens for the hovered box, not for the category, when there are several series', () => {
        const data = [{ x: 'Male', y: [1, 2, 3, 4, 5] }];
        const { tooltip: options } = buildAnalysisChartOptions({
            chartType: 'boxPlot',
            multiSeries: true,
            boxLabels,
            series: [
                { name: 'SK1', data },
                { name: 'SK2', data },
            ],
        });

        assert.equal(options.shared, false);
        assert.equal(options.intersect, true);
    });

    it('escapes the category and the series', () => {
        const { title } = tooltip({
            multiSeries: true,
            series: [{ name: 'A & B', data: [{ x: '<b>St. Anna</b>', y: [1, 2, 3, 4, 5] }] }],
        });

        assert.equal(title, '&lt;b&gt;St. Anna&lt;/b&gt; · A &amp; B');
    });
});
