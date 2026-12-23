// A map that cannot be loaded shows the translated text without the technical detail (#3067). Run with `npm run test:js`.
import assert from 'node:assert/strict';
import { it } from 'node:test';

import { renderMapError } from '../../../assets/js/geo-map/renderMapError.js';

it('shows the text and writes the error to the console only', (t) => {
    const log = t.mock.method(globalThis.console, 'error', () => {});
    const container = { innerHTML: '' };
    const error = new Error('GeoJSON request failed (503)');

    renderMapError(container, 'Die Karte konnte nicht geladen werden.', error);

    assert.match(
        container.innerHTML,
        /role="alert">Die Karte konnte nicht geladen werden\.<\/div>$/,
    );
    assert.doesNotMatch(container.innerHTML, /503/);
    assert.deepEqual(log.mock.calls[0].arguments, [error]);
});
