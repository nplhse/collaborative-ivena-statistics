/*
 * Align Trix's block elements with the rich-text sanitizer (#1665).
 *
 * Trix stores plain blocks as <div> and knows only one heading (<h1>). It loads <p>, <h2>, <h3> and <h4> as plain
 * blocks, so every save turned them into <div>. With this config plain blocks are <p>, Enter in a paragraph starts a
 * new <p>, and <h2>, <h3> and <h4> survive a load and save. The editor offers no heading button: headlines belong in
 * headline blocks, and headings in rich text only come from pasted or existing HTML. <h1> stays out, because the page
 * title is the page's <h1>. Image snippets from the media library are kept as they are (#2078, see below).
 *
 * This is a classic script, not a module: the editors start while the page is parsed, before module scripts run, so
 * the listener has to be registered by a script in <head>.
 */
(() => {
    const heading = (tagName) => ({ tagName, terminal: true, breakOnReturn: true, group: false });

    const configureTrixBlocks = (trix) => {
        const blocks = trix.config.blockAttributes;

        blocks.default = { ...blocks.default, tagName: 'p' };
        blocks.heading1 = heading('h2');
        blocks.heading3 = heading('h3');
        blocks.heading4 = heading('h4');
    };

    // Trix's own heading button would now make <h2>; the editor offers no heading button at all.
    const removeHeadingButton = (toolbar) => {
        toolbar?.querySelector('[data-trix-attribute="heading1"]')?.remove();
    };

    // Enter in a plain paragraph starts a new paragraph. Trix would only add a line break (<br>) inside the same <p>,
    // so text typed as several paragraphs stayed one. Shift+Enter keeps inserting a line break. Lists, headings,
    // quotes and code keep Trix's own Enter behaviour. Uses Trix's composition, which EasyAdmin bundles (Trix 2.1).
    const startParagraphsOnEnter = (editor) => {
        const composition = editor?.composition;
        if (!composition || composition.insertLineBreak.paragraphAware) {
            return;
        }

        const insertLineBreak = composition.insertLineBreak.bind(composition);
        const insertParagraphOrLineBreak = () => {
            const block = composition.getBlock();

            return block && !block.hasAttributes()
                ? composition.insertBlockBreak()
                : insertLineBreak();
        };
        insertParagraphOrLineBreak.paragraphAware = true;
        composition.insertLineBreak = insertParagraphOrLineBreak;
    };

    // Media snippets (#2078). Trix would rebuild a snippet's <img> as its own attachment and drop the figure, link,
    // lightbox, alt text and size. Each snippet becomes a content attachment instead: Trix shows it as a block it
    // does not edit and serializes the original snippet in data-trix-attachment, from which the server puts it back
    // (MediaFigureAttachmentUnwrapper; keep the content type in sync).
    const MEDIA_FIGURE_TYPE = 'application/vnd.cois.media-figure';
    // A snippet of MediaImageFigureHtmlBuilder: one figure, no nested figure, `page-content-image` in its class.
    const MEDIA_FIGURE =
        /<figure\s[^>]*?\bclass="[^"]*\bpage-content-image\b[^"]*"[^>]*>[\s\S]*?<\/figure>/g;

    const escapeAttribute = (value) =>
        value
            .replace(/&/g, '&amp;')
            .replace(/"/g, '&quot;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;');

    const wrapMediaFigures = (html) =>
        html.replace(MEDIA_FIGURE, (snippet) => {
            const attributes = JSON.stringify({ content: snippet, contentType: MEDIA_FIGURE_TYPE });

            return `<figure data-trix-attachment="${escapeAttribute(attributes)}" data-trix-content-type="${MEDIA_FIGURE_TYPE}"></figure>`;
        });

    // The media library copies its snippet as plain text, which Trix would insert as literal text.
    const pastedMediaHtml = (clipboard) => {
        for (const type of ['text/html', 'text/plain']) {
            const source = clipboard?.getData(type) ?? '';
            const wrapped = wrapMediaFigures(source);
            if (wrapped !== source) {
                return wrapped;
            }
        }

        return null;
    };

    const insertPastedMediaSnippets = (event) => {
        const editorElement = event.target?.closest?.('trix-editor');
        const html = editorElement?.editor ? pastedMediaHtml(event.clipboardData) : null;
        if (html === null) {
            return;
        }

        event.preventDefault();
        event.stopPropagation();
        editorElement.editor.recordUndoEntry('Paste');
        editorElement.editor.insertHTML(html);
    };

    document.addEventListener('trix-before-initialize', (event) => {
        if (typeof window.Trix !== 'undefined') {
            configureTrixBlocks(window.Trix);
        }

        // The editor loads the stored HTML from its input when it starts, right after this event.
        const input = event.target?.inputElement;
        if (input) {
            input.value = wrapMediaFigures(input.value);
        }
    });

    document.addEventListener('trix-initialize', (event) => {
        removeHeadingButton(event.target.toolbarElement);
        startParagraphsOnEnter(event.target.editor);
    });

    // Capture phase, so the snippet is handled before Trix's own paste handling on the editor.
    document.addEventListener('paste', insertPastedMediaSnippets, true);
})();
