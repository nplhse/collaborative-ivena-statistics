// Tests of the scheme-dependent chart data colours (#1278). Run with `npm run test:js`.
import assert from 'node:assert/strict';
import { afterEach, beforeEach, describe, it } from 'node:test';

import {
    categoryColor,
    chartColors,
    DARK_CHART_COLORS,
    LIGHT_CHART_COLORS,
} from '../../../assets/lib/chart-colors.js';
import { removeCategoryTokens, stubCategoryTokens } from './category-tokens.js';

// Element stub whose nearest `[data-bs-theme]` ancestor carries `theme` (null: no attribute).
const elementIn = (theme) => ({
    closest: () => (theme === null ? null : { getAttribute: () => theme }),
});

describe('chartColors', () => {
    it('returns the dark colours in dark mode', () => {
        assert.equal(chartColors(elementIn('dark')), DARK_CHART_COLORS);
    });

    it('returns the light colours in light mode and without a theme attribute', () => {
        assert.equal(chartColors(elementIn('light')), LIGHT_CHART_COLORS);
        assert.equal(chartColors(elementIn(null)), LIGHT_CHART_COLORS);
    });

    it('keeps the light colours the charts used before', () => {
        assert.deepEqual(LIGHT_CHART_COLORS, {
            emptyCell: '#f1f5f9',
            hiddenCell: '#bfc5cb',
            neutralSeries: '#495057',
            surface: '#ffffff',
            muchLower: '#f0a868',
            lower: '#fae0c8',
            aboutEqual: '#eef1f4',
            higher: '#bcd7f5',
            muchHigher: '#5b9bdc',
        });
    });

    it('gives a hidden cell another colour than a cell with 0 cases in both schemes', () => {
        assert.notEqual(LIGHT_CHART_COLORS.hiddenCell, LIGHT_CHART_COLORS.emptyCell);
        assert.notEqual(DARK_CHART_COLORS.hiddenCell, DARK_CHART_COLORS.emptyCell);
    });

    it('defines the same keys for both schemes', () => {
        assert.deepEqual(Object.keys(DARK_CHART_COLORS), Object.keys(LIGHT_CHART_COLORS));
    });
});

describe('categoryColor', () => {
    beforeEach(() => stubCategoryTokens());
    afterEach(() => removeCategoryTokens());

    it('returns the token of the category as rgb', () => {
        assert.deepEqual(categoryColor('urgency-1'), { fill: 'rgb(200, 0, 0)', outline: null });
    });

    it('returns the outline of a colour with too little contrast', () => {
        assert.deepEqual(categoryColor('urgency-2'), {
            fill: 'rgb(240, 160, 0)',
            outline: 'rgb(130, 80, 0)',
        });
    });

    it('is neutral for a category without a token', () => {
        assert.deepEqual(categoryColor('urgency-9'), {
            fill: LIGHT_CHART_COLORS.neutralSeries,
            outline: null,
        });
    });
});
