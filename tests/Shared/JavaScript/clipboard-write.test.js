// Tests of the clipboard helper of the copy-to-clipboard controller (#2395). Run with `npm run test:js`.
import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import { writeClipboard } from '../../../assets/lib/clipboard-write.js';

class FakeBlob {
    constructor(parts, options) {
        this.text = parts.join('');
        this.type = options.type;
    }
}

class FakeClipboardItem {
    constructor(items) {
        this.items = items;
    }
}

function fakeEnv({ write, writeText, withClipboardItem = true } = {}) {
    const calls = [];
    const clipboard = {};
    if (write !== undefined) {
        clipboard.write = async (items) => {
            calls.push(['write', items]);
            if ('reject' === write) {
                throw new Error('refused');
            }
        };
    }
    if (writeText !== undefined) {
        clipboard.writeText = async (text) => {
            calls.push(['writeText', text]);
            if ('reject' === writeText) {
                throw new Error('refused');
            }
        };
    }

    return {
        calls,
        env: {
            navigator: { clipboard },
            ClipboardItem: withClipboardItem ? FakeClipboardItem : undefined,
            Blob: FakeBlob,
        },
    };
}

describe('writeClipboard', () => {
    it('writes HTML and plain text together when the browser can', async () => {
        const { calls, env } = fakeEnv({ write: 'ok', writeText: 'ok' });

        const result = await writeClipboard(
            { text: '> Grüße\n> zweite Zeile', html: '<blockquote>Grüße</blockquote>' },
            env,
        );

        assert.equal(result, 'rich');
        assert.equal(calls.length, 1);
        const [item] = calls[0][1];
        assert.deepEqual(
            Object.fromEntries(Object.entries(item.items).map(([type, blob]) => [type, blob.text])),
            {
                'text/html': '<blockquote>Grüße</blockquote>',
                'text/plain': '> Grüße\n> zweite Zeile',
            },
        );
    });

    it('falls back to plain text when the browser refuses HTML', async () => {
        const { calls, env } = fakeEnv({ write: 'reject', writeText: 'ok' });

        const result = await writeClipboard({ text: 'plain', html: '<p>rich</p>' }, env);

        assert.equal(result, 'plain');
        assert.deepEqual(calls.at(-1), ['writeText', 'plain']);
    });

    it('copies plain text only when no HTML is given', async () => {
        const { calls, env } = fakeEnv({ write: 'ok', writeText: 'ok' });

        assert.equal(await writeClipboard({ text: '{"id": 7}' }, env), 'plain');
        assert.deepEqual(calls, [['writeText', '{"id": 7}']]);
    });

    it('copies plain text when ClipboardItem is missing', async () => {
        const { calls, env } = fakeEnv({
            write: 'ok',
            writeText: 'ok',
            withClipboardItem: false,
        });

        assert.equal(await writeClipboard({ text: 'plain', html: '<p>rich</p>' }, env), 'plain');
        assert.deepEqual(calls, [['writeText', 'plain']]);
    });

    it('reports a failure so the caller can copy by selection', async () => {
        assert.equal(
            await writeClipboard({ text: 'plain' }, fakeEnv({ writeText: 'reject' }).env),
            'failed',
        );
        assert.equal(await writeClipboard({ text: 'plain' }, { navigator: {} }), 'failed');
    });
});
