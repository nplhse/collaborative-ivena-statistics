// The heatmap tooltip goes into innerHTML, so every text value in it is escaped (#2511).
// Run with `npm run test:js`.
import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import { buildHeatmapTooltipContent } from '../../../assets/lib/benchmark-heatmap-tooltip.js';
import { formatShare, formatShareChange } from '../../../assets/lib/format-number.js';

const MARKUP = '<img src=x onerror=alert(1)>';
const ESCAPED = '&lt;img src=x onerror=alert(1)&gt;';
const format = {
    formatPercent: (value) => formatShare(value, 'de'),
    formatDelta: (value) => formatShareChange(value, 'de'),
    notApplicableLabel: 'n. a.',
    hiddenLabel: 'verborgen',
};

describe('benchmark heatmap tooltip', () => {
    it('escapes weekday, time bucket and both side labels', () => {
        const html = buildHeatmapTooltipContent(
            {
                weekday: MARKUP,
                bucket: MARKUP,
                primaryLabel: MARKUP,
                comparisonLabel: MARKUP,
                primaryShare: 12.5,
                comparisonShare: 10,
                delta: 2.5,
            },
            format,
        );

        assert.ok(!html.includes('<img'));
        assert.equal(html.split(ESCAPED).length - 1, 4);
    });

    it('keeps plain labels, shares and the difference as they are', () => {
        const html = buildHeatmapTooltipContent(
            {
                weekday: 'Mo',
                bucket: '08–10',
                primaryLabel: 'Klinikum Nord',
                comparisonLabel: 'Vergleich',
                primaryShare: 12.5,
                comparisonShare: 10,
                delta: 2.5,
            },
            format,
        );

        assert.equal(
            html,
            '<div class="fw-medium mb-1">Mo · 08–10</div>' +
                '<div class="small text-secondary">Klinikum Nord: 12,5\u00a0%</div>' +
                '<div class="small text-secondary">Vergleich: 10,0\u00a0%</div>' +
                '<div class="fw-bold mt-1 text-danger">Δ +2,5\u00a0%</div>',
        );
    });

    it('escapes the text of a withheld side and hides the difference', () => {
        const html = buildHeatmapTooltipContent(
            {
                weekday: 'Mo',
                bucket: '08–10',
                primaryLabel: 'A',
                comparisonLabel: 'B',
                primaryShare: null,
                comparisonShare: 10,
                delta: null,
                primarySuppressed: MARKUP,
            },
            format,
        );

        assert.ok(html.includes(`A: ${ESCAPED}`));
        assert.ok(html.includes('Δ verborgen'));
        assert.ok(!html.includes('n. a.'));
    });

    it('shows a side without cases and its difference as not applicable', () => {
        const html = buildHeatmapTooltipContent(
            {
                weekday: 'Mo',
                bucket: '08–10',
                primaryLabel: 'A',
                comparisonLabel: 'B',
                primaryShare: null,
                comparisonShare: 10,
                delta: null,
            },
            format,
        );

        assert.ok(html.includes('A: n. a.'));
        assert.ok(html.includes('Δ n. a.'));
    });
});
