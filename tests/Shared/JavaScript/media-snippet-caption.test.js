// Tests of the caption in image snippets of the media library (#2551). Run with `npm run test:js`.
import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import { withCaption } from '../../../assets/lib/media-snippet-caption.js';

const SNIPPET =
    '<figure class="card page-content-image"><a href="/media/x.jpg"><img src="/media/x.jpg" alt="x"></a></figure>';

describe('withCaption', () => {
    it('adds the trimmed caption as the last element of the figure', () => {
        assert.equal(
            withCaption(SNIPPET, '  The new explorer '),
            '<figure class="card page-content-image"><a href="/media/x.jpg"><img src="/media/x.jpg" alt="x"></a><figcaption>The new explorer</figcaption></figure>',
        );
    });

    it('escapes HTML in the caption', () => {
        assert.match(
            withCaption(SNIPPET, 'A & B </figure><b>'),
            /<figcaption>A &amp; B &lt;\/figure&gt;&lt;b&gt;<\/figcaption><\/figure>$/,
        );
    });

    it('leaves the snippet unchanged without a caption', () => {
        assert.equal(withCaption(SNIPPET, '   '), SNIPPET);
    });
});
