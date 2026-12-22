// The cases in tests/Fixtures/NumberFormat/cases.json hold for PHP and JavaScript alike (#2998).
// Run with `npm run test:js`.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { describe, it } from 'node:test';
import { URL } from 'node:url';

import { formatCount, formatFactor, formatShare } from '../../../assets/lib/format-number.js';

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
});
