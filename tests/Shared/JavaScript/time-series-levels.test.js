// Data levels of time series (#2997). Run with `npm run test:js`.
import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import {
    levelTooltip,
    missingRanges,
    movingAverage,
    movingAverageWindow,
    partialPointMarkers,
    partialWindows,
} from '../../../assets/lib/time-series-levels.js';

describe('time series data levels', () => {
    it('uses three months or seven days', () => {
        assert.equal(movingAverageWindow(['2024-01', '2024-02']), 3);
        assert.equal(movingAverageWindow(['2024-01-01']), 7);
    });

    it('averages a full window only', () => {
        // (10 + 20 + 30) / 3 = 20, (20 + 30 + 40) / 3 = 30.
        assert.deepEqual(movingAverage([10, 20, 30, 40], 3), [null, null, 20, 30]);
    });

    it('has no average for a window with a gap', () => {
        // The gap at index 2 empties the windows that end at 2, 3 and 4; (40 + 50 + 60) / 3 = 50.
        assert.deepEqual(movingAverage([10, 20, null, 40, 50, 60], 3), [
            null,
            null,
            null,
            null,
            null,
            50,
        ]);
    });

    it('keeps a real zero in the average', () => {
        // (0 + 0 + 3) / 3 = 1.
        assert.deepEqual(movingAverage([0, 0, 3], 3), [null, null, 1]);
    });

    it('marks windows with a partial point', () => {
        assert.deepEqual(
            partialWindows(['complete', 'partial', 'complete', 'complete', 'complete'], 3),
            [false, true, true, true, false],
        );
    });

    it('places hollow markers on partial points', () => {
        assert.deepEqual(partialPointMarkers(['complete', 'partial'], 0, '#206bc4'), [
            {
                seriesIndex: 0,
                dataPointIndex: 1,
                size: 4,
                fillColor: '#ffffff',
                strokeColor: '#206bc4',
            },
        ]);
    });

    it('names the level in the tooltip', () => {
        const texts = { missing: 'Keine Daten', partial: 'unvollständig' };
        assert.equal(levelTooltip('', 'missing', texts), 'Keine Daten');
        assert.equal(levelTooltip('12', 'partial', texts), '12 (unvollständig)');
        assert.equal(levelTooltip('0', 'complete', texts), '0');
    });

    it('joins neighbouring missing points and keeps separate ones apart', () => {
        const levels = ['missing', 'missing', 'complete', 'missing', 'partial'];
        assert.deepEqual(missingRanges(levels), [
            { from: 0, to: 1 },
            { from: 3, to: 3 },
        ]);
    });
});
