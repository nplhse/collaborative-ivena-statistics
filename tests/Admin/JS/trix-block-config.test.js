// Tests of the Trix block config of the admin rich-text editor (#1665). Run with `npm run test:js`.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { describe, it } from 'node:test';
import vm from 'node:vm';

const script = readFileSync(
    new URL('../../../assets/admin-trix-blocks.js', import.meta.url),
    'utf8',
);

// Minimal stand-in for Trix's default toolbar: the buttons' trix attributes in order.
class FakeToolbar {
    constructor() {
        this.attributes = ['bold', 'heading1', 'quote'];
    }

    querySelector(selector) {
        const attribute = selector.match(/data-trix-attribute="([^"]+)"/)[1];
        if (!this.attributes.includes(attribute)) {
            return null;
        }

        return {
            remove: () => (this.attributes = this.attributes.filter((name) => name !== attribute)),
        };
    }
}

// Minimal stand-in for Trix's composition: the current block's attributes and the calls of the Enter handling.
class FakeComposition {
    constructor(blockAttributes) {
        this.blockAttributes = blockAttributes;
        this.calls = [];
    }

    getBlock() {
        return { hasAttributes: () => this.blockAttributes.length > 0 };
    }

    insertBlockBreak() {
        this.calls.push('insertBlockBreak');
    }

    insertLineBreak() {
        this.calls.push('insertLineBreak');
    }
}

// Runs the classic script with a fake document and Trix 2 defaults. The script creates its objects in the vm realm;
// the tests spread them into this realm before comparing.
const runScript = () => {
    const listeners = {};
    const window = {
        Trix: {
            config: {
                blockAttributes: {
                    default: { tagName: 'div', parse: false },
                    quote: { tagName: 'blockquote', nestable: true },
                    heading1: { tagName: 'h1', terminal: true, breakOnReturn: true, group: false },
                },
            },
        },
    };
    const document = {
        addEventListener: (type, listener) => (listeners[type] = listener),
    };
    vm.runInNewContext(script, { window, document });

    return { listeners, blocks: window.Trix.config.blockAttributes };
};

const configuredBlocks = () => {
    const { listeners, blocks } = runScript();
    listeners['trix-before-initialize']({ target: {} });

    return blocks;
};

const initializedToolbar = () => {
    const { listeners } = runScript();
    const toolbar = new FakeToolbar();
    listeners['trix-initialize']({ target: { toolbarElement: toolbar } });

    return toolbar;
};

const initializedComposition = (blockAttributes) => {
    const { listeners } = runScript();
    const composition = new FakeComposition(blockAttributes);
    listeners['trix-initialize']({ target: { toolbarElement: null, editor: { composition } } });

    return composition;
};

const SNIPPET =
    '<figure class="card page-content-image page-content-image--size-md"><a href="/media/x.jpg" data-fslightbox="content-gallery">' +
    '<img src="/media/x.jpg" alt="Tom &amp; Jerry" loading="lazy"></a><figcaption>Age &lt; 18</figcaption></figure>';

// The attachment the script makes of SNIPPET: the snippet as JSON in an attribute, escaped for HTML.
const SNIPPET_ATTACHMENT =
    '<figure data-trix-attachment="' +
    JSON.stringify({ content: SNIPPET, contentType: 'application/vnd.cois.media-figure' })
        .replace(/&/g, '&amp;')
        .replace(/"/g, '&quot;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;') +
    '" data-trix-content-type="application/vnd.cois.media-figure"></figure>';

const loadedInputValue = (value) => {
    const { listeners } = runScript();
    const input = { value };
    listeners['trix-before-initialize']({ target: { inputElement: input } });

    return input.value;
};

// Fires the paste listener on an editor and returns what it inserted, or null if it left the paste to Trix.
const paste = (clipboard) => {
    const { listeners } = runScript();
    const calls = [];
    const editorElement = {
        editor: {
            recordUndoEntry: (name) => calls.push(`undo:${name}`),
            insertHTML: (html) => calls.push(html),
        },
    };
    const event = {
        target: { closest: (selector) => (selector === 'trix-editor' ? editorElement : null) },
        clipboardData: { getData: (type) => clipboard[type] ?? '' },
        preventDefault: () => calls.push('preventDefault'),
        stopPropagation: () => calls.push('stopPropagation'),
    };
    listeners.paste(event);

    return calls;
};

describe('admin-trix-blocks.js', () => {
    it('stores plain blocks as paragraphs and keeps them unparsed', () => {
        assert.deepEqual({ ...configuredBlocks().default }, { tagName: 'p', parse: false });
    });

    it('keeps h2 headings as the first heading block', () => {
        assert.deepEqual(
            { ...configuredBlocks().heading1 },
            {
                tagName: 'h2',
                terminal: true,
                breakOnReturn: true,
                group: false,
            },
        );
    });

    it('adds h3 and h4 as heading blocks and leaves other blocks alone', () => {
        const blocks = configuredBlocks();

        assert.equal(blocks.heading3.tagName, 'h3');
        assert.equal(blocks.heading4.tagName, 'h4');
        assert.equal(blocks.heading3.terminal, true);
        assert.deepEqual({ ...blocks.quote }, { tagName: 'blockquote', nestable: true });
    });

    it('removes the heading button and keeps the other buttons', () => {
        assert.deepEqual([...initializedToolbar().attributes], ['bold', 'quote']);
    });

    it('starts a new paragraph on Enter in a plain paragraph', () => {
        const composition = initializedComposition([]);

        composition.insertLineBreak();

        assert.deepEqual(composition.calls, ['insertBlockBreak']);
    });

    it('keeps Trix Enter behaviour in headings, lists and quotes', () => {
        const composition = initializedComposition(['heading1']);

        composition.insertLineBreak();

        assert.deepEqual(composition.calls, ['insertLineBreak']);
    });

    it('wraps the Enter handling only once when the editor is initialized again', () => {
        const { listeners } = runScript();
        const composition = new FakeComposition([]);
        const event = { target: { toolbarElement: null, editor: { composition } } };
        listeners['trix-initialize'](event);
        listeners['trix-initialize'](event);

        composition.insertLineBreak();

        assert.deepEqual(composition.calls, ['insertBlockBreak']);
    });

    it('copes with an editor without toolbar', () => {
        const { listeners } = runScript();

        assert.doesNotThrow(() =>
            listeners['trix-initialize']({ target: { toolbarElement: null } }),
        );
    });

    it('wraps stored media snippets before the editor loads them', () => {
        assert.equal(
            loadedInputValue(`<p>Before</p>${SNIPPET}<p>After</p>`),
            `<p>Before</p>${SNIPPET_ATTACHMENT}<p>After</p>`,
        );
    });

    it('leaves stored HTML without media snippets and figures of other classes alone', () => {
        const html = '<p>Text</p><figure class="other"><img src="/x.png"></figure>';

        assert.equal(loadedInputValue(html), html);
    });

    it('does not wrap an attachment again, as a draft may store it', () => {
        assert.equal(
            loadedInputValue(`<p>${SNIPPET_ATTACHMENT}</p>`),
            `<p>${SNIPPET_ATTACHMENT}</p>`,
        );
    });

    it('inserts a media snippet copied as plain text as an attachment', () => {
        assert.deepEqual(paste({ 'text/plain': SNIPPET }), [
            'preventDefault',
            'stopPropagation',
            'undo:Paste',
            SNIPPET_ATTACHMENT,
        ]);
    });

    it('prefers the HTML of the clipboard when it holds a media snippet', () => {
        assert.deepEqual(
            paste({ 'text/html': `<p>Intro</p>${SNIPPET}`, 'text/plain': 'Intro' }).at(-1),
            `<p>Intro</p>${SNIPPET_ATTACHMENT}`,
        );
    });

    it('leaves other pastes to Trix', () => {
        assert.deepEqual(paste({ 'text/html': '<p>Text</p>', 'text/plain': 'Text' }), []);
    });
});
