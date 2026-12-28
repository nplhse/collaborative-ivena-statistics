// Tests of the shared heatmap colour scale (#1283). Run with `npm run test:js`.
//
// Cells with 0 cases get the empty colour. The non-zero values are sorted; the breaks are the minimum,
// the values at the 20/40/60/80 % positions (index = round(p × (n − 1))) and the maximum, without
// duplicates. Each interval gets the next colour from light to dark blue (#3011).
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { describe, it } from 'node:test';
import { URL } from 'node:url';

import {
    buildDifferenceHeatmapColorScale,
    buildHeatmapColorScale,
    HEATMAP_COLORS,
} from '../../../assets/lib/build-analysis-heatmap-options.js';
import { DARK_CHART_COLORS, LIGHT_CHART_COLORS } from '../../../assets/lib/chart-colors.js';

const EMPTY = '#f1f5f9';
const LIGHTEST = '#abd0fd';
const LIGHT = '#79aeef';
const MIDDLE = '#468ee1';
const DARK = '#1a71cb';
const DARKEST = '#17589e';

describe('buildHeatmapColorScale', () => {
    it('has only the empty range when no cell has cases', () => {
        assert.deepEqual(buildHeatmapColorScale([[0, 0], [0]]), {
            min: 0,
            max: 1,
            ranges: [{ from: 0, to: 0, color: EMPTY }],
        });
    });

    it('uses the middle colour when all non-zero cells are equal', () => {
        assert.deepEqual(buildHeatmapColorScale([[5, 0], [5]]), {
            min: 0,
            max: 5,
            ranges: [
                { from: 0, to: 0, color: EMPTY },
                { from: 5, to: 5, color: MIDDLE },
            ],
        });
    });

    it('splits 1 to 10 at 3, 5, 6 and 8 and ignores zeros', () => {
        // n = 10, positions round(1.8) = 2, round(3.6) = 4, round(5.4) = 5, round(7.2) = 7
        // → values 3, 5, 6, 8; breaks 1, 3, 5, 6, 8, 10; five intervals, one colour each.
        const matrix = [
            [1, 2, 3, 0],
            [4, 5, 6, 0],
            [7, 8, 9, 10],
        ];

        assert.deepEqual(buildHeatmapColorScale(matrix), {
            min: 0,
            max: 10,
            ranges: [
                { from: 0, to: 0, color: EMPTY },
                { from: 1, to: 3, color: LIGHTEST },
                { from: 3, to: 5, color: LIGHT },
                { from: 5, to: 6, color: MIDDLE },
                { from: 6, to: 8, color: DARK },
                { from: 8, to: 10, color: DARKEST },
            ],
        });
    });

    it('drops duplicate breaks', () => {
        // n = 5, every percentile position (1, 2, 2, 3) holds 1 → breaks 1 and 9, one interval.
        assert.deepEqual(buildHeatmapColorScale([[1, 1, 1, 1, 9]]), {
            min: 0,
            max: 9,
            ranges: [
                { from: 0, to: 0, color: EMPTY },
                { from: 1, to: 9, color: LIGHTEST },
            ],
        });
    });

    it('takes the empty colour from the caller', () => {
        const scale = buildHeatmapColorScale([[0, 2]], '#333333');

        assert.deepEqual(scale.ranges[0], { from: 0, to: 0, color: '#333333' });
    });

    it('has a legend with the same colours', () => {
        const legend = readFileSync(
            new URL(
                '../../../src/Statistics/UI/Twig/templates/_heatmap_legend.html.twig',
                import.meta.url,
            ),
            'utf8',
        );

        assert.deepEqual(legend.match(/#[0-9a-f]{6}/g), HEATMAP_COLORS);
    });
});

// #3460: differences in percentage points with one decimal.
describe('buildDifferenceHeatmapColorScale', () => {
    const levelsOf = (values, maxAbsDelta, colors = LIGHT_CHART_COLORS) => {
        const { ranges } = buildDifferenceHeatmapColorScale(maxAbsDelta, colors);

        return values.map((value) => {
            const matches = ranges.filter(({ from, to }) => value >= from && value <= to);
            assert.equal(matches.length, 1, `${value} belongs to one range`);

            return Object.keys(colors).find((key) => colors[key] === matches[0].color);
        });
    };

    it('shows the direction, with a neutral middle and strong colours from half of the largest difference', () => {
        assert.deepEqual(
            levelsOf([-2.7, -1.4, -1.3, -0.2, -0.1, 0, 0.1, 0.2, 1.3, 1.4, 2.7], 2.7),
            [
                'muchLower',
                'muchLower',
                'lower',
                'lower',
                'aboutEqual',
                'aboutEqual',
                'aboutEqual',
                'higher',
                'higher',
                'muchHigher',
                'muchHigher',
            ],
        );
    });

    it('keeps small differences weak', () => {
        assert.deepEqual(levelsOf([-0.4, 0.3, 0.4], 0.4), ['lower', 'higher', 'higher']);
        assert.deepEqual(levelsOf([-0.5, 0.5], 0.5), ['muchLower', 'muchHigher']);
    });

    it('has the same colours in the legend', () => {
        const legend = readFileSync(
            new URL(
                '../../../src/Statistics/UI/Twig/templates/_heatmap_difference_legend.html.twig',
                import.meta.url,
            ),
            'utf8',
        );
        const keys = ['muchLower', 'lower', 'aboutEqual', 'higher', 'muchHigher'];

        assert.deepEqual(
            legend.match(/#[0-9a-f]{6}/g),
            keys.flatMap((key) => [LIGHT_CHART_COLORS[key], DARK_CHART_COLORS[key]]),
        );
    });
});
