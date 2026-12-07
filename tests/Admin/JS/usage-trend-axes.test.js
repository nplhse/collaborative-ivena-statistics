// Tests of the y axes of the usage trend chart (#2112). Run with `npm run test:js`.
import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import {
    MAU_OWN_AXIS_RATIO,
    needsOwnMauAxis,
    usageTrendYAxes,
} from '../../../assets/lib/usage-trend-axes.js';

const names = { dau: 'DAU', wau: 'WAU', mau: 'MAU' };
const formatter = (value) => String(value);

describe('needsOwnMauAxis', () => {
    it('uses the ratio 4', () => {
        assert.equal(MAU_OWN_AXIS_RATIO, 4);
    });

    const cases = [
        // dau, wau, mau, own axis, why
        [[2, 3], [5, 6], [12, 15], false, 'MAU 15 is 2.5 × WAU 6'],
        [[2, 3], [4, 5], [18, 20], false, 'MAU 20 is exactly 4 × WAU 5'],
        [[2, 3], [4, 5], [18, 21], true, 'MAU 21 is more than 4 × WAU 5'],
        [[3, 12], [4, 5], [30, 40], false, 'DAU 12 counts as well: 40 is 3.3 × 12'],
        [[1, null], [null, 2], [null, 9], true, 'null days are skipped: 9 is 4.5 × WAU 2'],
        [[], [], [3], true, 'only MAU has values'],
        [[], [], [], false, 'no values at all'],
    ];

    for (const [dau, wau, mau, expected, why] of cases) {
        it(`gives MAU its own axis: ${expected} (${why})`, () => {
            assert.equal(needsOwnMauAxis({ dau, wau, mau }), expected);
        });
    }
});

describe('usageTrendYAxes', () => {
    it('keeps one shared axis while the values are close together', () => {
        const axis = usageTrendYAxes({ dau: [2], wau: [5], mau: [12] }, names, formatter);

        assert.deepEqual(axis, { min: 0, forceNiceScale: true, labels: { formatter } });
    });

    it('puts MAU on a titled right axis and DAU and WAU on the left', () => {
        const [left, right] = usageTrendYAxes({ dau: [2], wau: [5], mau: [60] }, names, formatter);

        assert.deepEqual(left, {
            min: 0,
            forceNiceScale: true,
            labels: { formatter },
            seriesName: ['DAU', 'WAU'],
        });
        assert.deepEqual(right, {
            min: 0,
            forceNiceScale: true,
            labels: { formatter },
            seriesName: 'MAU',
            opposite: true,
            title: { text: 'MAU' },
        });
    });
});
