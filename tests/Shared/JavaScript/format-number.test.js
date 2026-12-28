// The cases in tests/Fixtures/NumberFormat/cases.json hold for PHP and JavaScript alike (#2998).
// Run with `npm run test:js`.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { describe, it } from 'node:test';
import { URL } from 'node:url';

import {
    formatCount,
    formatFactor,
    formatShare,
    formatShareChange,
} from '../../../assets/lib/format-number.js';

const cases = JSON.parse(
    readFileSync(new URL('../../Fixtures/NumberFormat/cases.json', import.meta.url), 'utf8'),
);

describe('format-number', () => {
    for (const locale of ['de', 'en']) {
        it(`formats shares in ${locale}`, () => {
            for (const c of [...cases.share, ...cases.shareShort]) {
                assert.equal(formatShare(c.value, locale), c[locale], `share ${c.value}`);
            }
        });

        it(`formats counts in ${locale}`, () => {
            for (const c of cases.count) {
                assert.equal(formatCount(c.value, locale), c[locale], `count ${c.value}`);
            }
        });

        it(`formats factors in ${locale}`, () => {
            for (const c of cases.factor) {
                assert.equal(formatFactor(c.value, locale), c[locale], `factor ${c.value}`);
            }
        });
    }

    it('drops the zero decimal of an axis tick, but not the rounding limits', () => {
        const tick = (value) => formatShare(value, 'de', { dropZeroFraction: true });

        assert.equal(tick(25), '25\u00a0%');
        assert.equal(tick(12.34), '12,3\u00a0%');
        assert.equal(tick(0.02), '<\u00a00,1\u00a0%');
    });

    it('formats a difference of shares with its sign and without the rounding limits', () => {
        assert.equal(formatShareChange(1.23, 'de'), '+1,2\u00a0%');
        assert.equal(formatShareChange(-0.04, 'en'), '0.0%');
        assert.equal(formatShareChange(-2.5, 'en'), '-2.5%');
    });
});
