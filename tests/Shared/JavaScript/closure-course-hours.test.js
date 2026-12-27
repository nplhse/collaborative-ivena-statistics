// The course charts write hours before and after the closure with the unit of the page language (#3300).
// Run with `npm run test:js`.
import assert from 'node:assert/strict';
import { it } from 'node:test';
import { slotBoundaryLabels } from '../../../assets/lib/build-closure-course-chart-options.js';

it('writes the hour offsets with the unit of the payload', () => {
    const labels = slotBoundaryLabels({
        hourUnit: 'Std.',
        points: [{ offset: -1 }, { offset: 0 }],
    });

    assert.deepEqual(labels, ['−1\u00a0Std.', '0\u00a0Std.', '+1\u00a0Std.']);
});
