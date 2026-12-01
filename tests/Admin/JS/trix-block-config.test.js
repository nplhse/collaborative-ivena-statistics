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
    listeners['trix-before-initialize']();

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
});
