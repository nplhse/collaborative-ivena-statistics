// Hidden chart cells (#1858). Run with `npm run test:js`.
import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import { pointTooltip } from '../../../assets/lib/suppressed-cells.js';

describe('suppressed chart cells', () => {
    it('shows the hidden text instead of the value', () => {
        assert.equal(pointTooltip(null, '< 10'), '< 10');
        assert.equal(pointTooltip(12.4, null), '12');
        assert.equal(pointTooltip(null, null), '');
    });
});
