// Tests of the axis label wrapping of the closure duration charts (#1022). Run with `npm run test:js`.
import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import { wrapAxisLabel } from '../../../assets/lib/wrap-axis-label.js';

describe('wrapAxisLabel', () => {
    it('keeps a short label on one line', () => {
        assert.equal(wrapAxisLabel('Chirurgie'), 'Chirurgie');
    });

    it('wraps a long label at spaces without cutting words', () => {
        assert.deepEqual(wrapAxisLabel('HNO (Hals-Nasen-Ohren-Heilkunde) Station'), [
            'HNO',
            '(Hals-Nasen-Ohren-Heilkunde)',
            'Station',
        ]);
        assert.deepEqual(wrapAxisLabel('Innere Medizin (1. Medizinische Klinik)'), [
            'Innere Medizin (1.',
            'Medizinische',
            'Klinik)',
        ]);
    });
});
