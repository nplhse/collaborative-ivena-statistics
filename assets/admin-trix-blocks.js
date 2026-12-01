/*
 * Align Trix's block elements with the rich-text sanitizer (#1665).
 *
 * Trix stores plain blocks as <div> and knows only one heading (<h1>). It loads <p>, <h2>, <h3> and <h4> as plain
 * blocks, so every save turned them into <div>. With this config plain blocks are <p>, Enter in a paragraph starts a
 * new <p>, and <h2>, <h3> and <h4> survive a load and save. The editor offers no heading button: headlines belong in
 * headline blocks, and headings in rich text only come from pasted or existing HTML. <h1> stays out, because the page
 * title is the page's <h1>.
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

    document.addEventListener('trix-before-initialize', () => {
        if (typeof window.Trix !== 'undefined') {
            configureTrixBlocks(window.Trix);
        }
    });

    document.addEventListener('trix-initialize', (event) => {
        removeHeadingButton(event.target.toolbarElement);
        startParagraphsOnEnter(event.target.editor);
    });
})();
