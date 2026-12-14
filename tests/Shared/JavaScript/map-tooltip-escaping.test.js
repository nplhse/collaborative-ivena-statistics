// Hospital names in Leaflet map tooltips are shown as text (#2514). Run with `npm run test:js`.
import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import { escapeHtml } from '../../../assets/js/geo-map/escapeHtml.js';
import { hospitalPopulationTooltipContent } from '../../../assets/js/geo-map/hospitalPopulationTooltip.js';

const LABELS = { tier: 'Tier', location: 'Location', beds: 'Beds' };

describe('escapeHtml (catalog orientation map pins)', () => {
    it('turns markup in a hospital name into text', () => {
        assert.equal(
            escapeHtml('<b>St. Anna & "Co"</b>'),
            '&lt;b&gt;St. Anna &amp; &quot;Co&quot;&lt;/b&gt;',
        );
    });

    it('keeps a plain name unchanged', () => {
        assert.equal(escapeHtml('Klinikum Nord'), 'Klinikum Nord');
    });
});

describe('hospitalPopulationTooltipContent', () => {
    it('shows markup in the name, location and care level as text', () => {
        const content = hospitalPopulationTooltipContent(
            {
                name: '<b>St. Anna</b>',
                careLevel: '<i>Basic</i>',
                location: 'Nord & <u>Süd</u>',
                beds: 120,
            },
            LABELS,
        );

        assert.equal(
            content,
            '<strong>&lt;b&gt;St. Anna&lt;/b&gt;</strong><br/>' +
                'Tier: &lt;i&gt;Basic&lt;/i&gt;<br/>' +
                'Location: Nord &amp; &lt;u&gt;Süd&lt;/u&gt;<br/>' +
                'Beds: 120',
        );
    });

    it('escapes the labels and falls back for missing values', () => {
        const content = hospitalPopulationTooltipContent(
            { name: 'Klinikum Nord', careLevel: null, location: null, beds: null },
            { tier: 'Tier <x>', location: 'Location', beds: 'Beds' },
        );

        assert.equal(
            content,
            '<strong>Klinikum Nord</strong><br/>Tier &lt;x&gt;: n/a<br/>Location: n/a<br/>Beds: 0',
        );
    });
});
