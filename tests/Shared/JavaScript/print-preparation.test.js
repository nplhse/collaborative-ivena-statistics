import assert from 'node:assert/strict';
import { test } from 'node:test';
import {
    fitChartsToPaper,
    loadPendingFrames,
    rememberMapWidths,
    restoreChartsAfterPrint,
    setPageFooter,
} from '../../../assets/lib/print-preparation.js';

class FakeElement {
    constructor(attributes = {}, extra = {}) {
        this.attributes = new Map(Object.entries(attributes));
        Object.assign(this, extra);
    }

    hasAttribute(name) {
        return this.attributes.has(name);
    }

    getAttribute(name) {
        return this.attributes.get(name) ?? null;
    }

    setAttribute(name, value) {
        this.attributes.set(name, value);
    }

    removeAttribute(name) {
        this.attributes.delete(name);
    }
}

const rootWith = (elements) => ({ querySelectorAll: () => elements });

test('gives a chart a viewBox from its drawn size and removes it again', () => {
    const svg = new FakeElement({ width: '1200', height: '300.5' });
    const root = rootWith([svg]);

    fitChartsToPaper(root);
    assert.equal(svg.getAttribute('viewBox'), '0 0 1200 300.5');

    restoreChartsAfterPrint(root);
    assert.equal(svg.hasAttribute('viewBox'), false);
    assert.equal(svg.hasAttribute('data-print-viewbox'), false);
});

test('leaves relative sizes and an existing viewBox alone', () => {
    const relative = new FakeElement({ width: '100%', height: '300' });
    const existing = new FakeElement({ width: '200', height: '100', viewBox: '0 0 20 10' });

    fitChartsToPaper(rootWith([relative, existing]));

    assert.equal(relative.hasAttribute('viewBox'), false);
    assert.equal(existing.getAttribute('viewBox'), '0 0 20 10');
    assert.equal(existing.hasAttribute('data-print-viewbox'), false);
});

test('hands the drawn width of a map to the print styles', () => {
    const properties = new Map();
    const map = new FakeElement(
        {},
        { clientWidth: 1110, style: { setProperty: (name, value) => properties.set(name, value) } },
    );

    rememberMapWidths(rootWith([map]));

    assert.equal(properties.get('--print-map-width'), '1110px');
});

test('switches lazy frames to eager and waits until they loaded', async () => {
    let finish;
    const frame = new FakeElement(
        { loading: 'lazy' },
        { loaded: new Promise((resolve) => (finish = resolve)) },
    );
    let done = false;

    const pending = loadPendingFrames(rootWith([frame]), 1000).then(() => (done = true));
    await Promise.resolve();

    assert.equal(frame.getAttribute('loading'), 'eager');
    assert.equal(done, false);

    finish();
    await pending;
    assert.equal(done, true);
});

test('still prints when a frame does not answer', async () => {
    const frame = new FakeElement({ loading: 'lazy' }, { loaded: new Promise(() => {}) });

    await loadPendingFrames(rootWith([frame]), 5);

    assert.equal(frame.getAttribute('loading'), 'eager');
});

function pageWith({ heading, title = 'Tab title', context = null }) {
    const properties = new Map();
    const elements = {
        '.print-header': {
            dataset: {
                printFooter: 'Statistics v1.0 · Retrieved on Mar 1, 2026',
                printPageLabel: 'Page',
            },
        },
        '[data-print-context]': context,
        h1: heading ? { textContent: heading } : null,
    };

    return {
        properties,
        root: {
            title,
            documentElement: {
                style: { setProperty: (name, value) => properties.set(name, value) },
            },
            querySelector: (selector) => elements[selector],
        },
    };
}

test('names title, scope and period in the page footer', () => {
    const { root, properties } = pageWith({
        heading: '\n  Case flow\n ',
        context: { dataset: {}, textContent: 'Hospital "North" · 2025' },
    });

    setPageFooter(root);

    assert.equal(
        properties.get('--print-footer-page'),
        '"Case flow · Hospital \\"North\\" · 2025"',
    );
    assert.equal(
        properties.get('--print-footer-origin'),
        '"Statistics v1.0 · Retrieved on Mar 1, 2026"',
    );
    assert.equal(properties.get('--print-page-label'), '"Page"');
});

test('takes the footer of a comparison from the attribute and the title of a page without heading', () => {
    const { root, properties } = pageWith({
        context: {
            dataset: { printContext: 'A · 2025 / B · 2024' },
            textContent: 'the whole card',
        },
    });

    setPageFooter(root);

    assert.equal(properties.get('--print-footer-page'), '"Tab title · A · 2025 / B · 2024"');
});
