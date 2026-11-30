// Hidden chart cells (#1858). Run with `npm run test:js`.
import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import { movingAverageSkippingHidden, pointTooltip } from '../../../assets/lib/suppressed-cells.js';

describe('suppressed chart cells', () => {
    it('averages only the shown points of each window', () => {
        // Window 3: [10] → 10, [10, null] → 10, [10, null, 20] → 15, [null, 20, null] → 20, [20, null, null] → 20.
        assert.deepEqual(
            movingAverageSkippingHidden([10, null, 20, null, null], 3),
            [10, 10, 15, 20, 20],
        );
    });

    it('leaves a window without shown points empty', () => {
        assert.deepEqual(movingAverageSkippingHidden([null, null, 30], 2), [null, null, 30]);
    });

    it('shows the hidden text instead of the value', () => {
        assert.equal(pointTooltip(null, '< 10'), '< 10');
        assert.equal(pointTooltip(12.4, null), '12');
        assert.equal(pointTooltip(null, null), '');
    });
});
