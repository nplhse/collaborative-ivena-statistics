// The ratio axis of the closure charts writes the percent sign by the language of the page (#3173).
// Run with `npm run test:js`.
import assert from 'node:assert/strict';
import { afterEach, it } from 'node:test';
import { buildVolumeRatioChartOptions } from '../../../assets/lib/build-closure-course-chart-options.js';

afterEach(() => delete globalThis.document);

for (const [lang, expected] of [
    ['en', '125%'],
    ['de', '125\u00a0%'],
]) {
    it(`writes whole percentages on the axis in ${lang}`, () => {
        globalThis.document = { documentElement: { lang } };

        const { options } = buildVolumeRatioChartOptions({ labels: [] }, [], null, () => '');

        assert.equal(options.yaxis.labels.formatter(124.6), expected);
    });
}
