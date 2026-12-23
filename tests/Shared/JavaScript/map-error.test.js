// A map that cannot be loaded shows the notice of its template, without the technical detail (#3067). Run with `npm run test:js`.
import assert from 'node:assert/strict';
import { it } from 'node:test';

import { renderMapError } from '../../../assets/js/geo-map/renderMapError.js';

it('shows the notice and writes the error to the console only', (t) => {
    const log = t.mock.method(globalThis.console, 'error', () => {});
    const shown = [];
    const container = { replaceChildren: (...nodes) => shown.push(...nodes) };
    const template = { content: { cloneNode: () => 'notice' } };
    const error = new Error('GeoJSON request failed (503)');

    renderMapError(container, template, error);

    assert.deepEqual(shown, ['notice']);
    assert.deepEqual(log.mock.calls[0].arguments, [error]);
});
