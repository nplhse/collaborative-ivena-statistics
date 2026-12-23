import assert from 'node:assert/strict';
import { test } from 'node:test';
import { barSeriesEntries } from '../../../assets/lib/build-closure-course-chart-options.js';

test('names the bar series with the labels of the page', () => {
    const entries = barSeriesEntries({ sk2: [1, 2], cathlab: [] }, { sk1: 'SC1', sk2: 'SC2' });

    assert.deepEqual(
        entries.map((entry) => [entry.key, entry.meta.name]),
        [['sk2', 'SC2']],
    );
});
