// Tests that a hidden heatmap cell is not drawn as 0 (#2996). Run with `npm run test:js`.
//
// ApexCharts colours a cell by the range that contains its value (`from <= value <= to`), otherwise with the base
// colour of the chart. null counts as 0 in this comparison, NaN is in no range.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { describe, it } from 'node:test';
import { URL } from 'node:url';

import { buildAnalysisHeatmapOptions } from '../../../assets/lib/build-analysis-heatmap-options.js';
import {
    buildHeatmapSeries,
    toggleHiddenCellLegend,
} from '../../../assets/lib/build-heatmap-series.js';
import { DARK_CHART_COLORS, LIGHT_CHART_COLORS } from '../../../assets/lib/chart-colors.js';
import { exportNoteIn } from '../../../assets/lib/chart-png-export.js';

const colourOf = (options, value) =>
    options.plotOptions.heatmap.colorScale.ranges.findLast(
        ({ from, to }) => value >= from && value <= to,
    )?.color ?? options.colors[0];

describe('hidden heatmap cells', () => {
    it('keeps an observed 0 and gives a hidden cell no value', () => {
        const [series] = buildHeatmapSeries(['Early'], ['Mon', 'Tue', 'Wed'], [[0], [null], [7]]);

        assert.deepEqual(
            series.data.map(({ y }) => y),
            [0, Number.NaN, 7],
        );
    });

    it('draws 0 in the empty colour and a hidden cell in the hidden colour', () => {
        for (const colors of [LIGHT_CHART_COLORS, DARK_CHART_COLORS]) {
            const options = buildAnalysisHeatmapOptions(
                { rowLabels: ['Mon', 'Tue'], columnLabels: ['Early'], matrix: [[0], [null]] },
                { colors },
            );
            const [zero, hidden] = options.series[0].data;

            assert.equal(colourOf(options, zero.y), colors.emptyCell);
            assert.equal(colourOf(options, hidden.y), colors.hiddenCell);
        }
    });

    it('names the hidden colour only when the matrix has a hidden cell', () => {
        const legend = { hidden: true };
        const chart = { parentElement: { querySelector: () => legend } };

        toggleHiddenCellLegend(chart, [[0, null]]);
        assert.equal(legend.hidden, false);

        toggleHiddenCellLegend(chart, [[0, 3]]);
        assert.equal(legend.hidden, true);
    });

    it('writes only the notes of visible legends into the image', () => {
        const legend = (note, hidden) => ({ hidden, getAttribute: () => note });
        const card = (hidden) => ({
            querySelectorAll: () => [
                legend('lighter = less, darker = more', false),
                legend('grey = not shown', hidden),
            ],
        });

        assert.equal(exportNoteIn(card(true)), 'lighter = less, darker = more');
        assert.equal(exportNoteIn(card(false)), 'lighter = less, darker = more, grey = not shown');
    });

    it('has a legend swatch with the hidden colours', () => {
        const css = readFileSync(
            new URL('../../../assets/styles/charts.css', import.meta.url),
            'utf8',
        );

        assert.ok(
            css.includes(
                `background: light-dark(${LIGHT_CHART_COLORS.hiddenCell}, ${DARK_CHART_COLORS.hiddenCell});`,
            ),
        );
    });
});
