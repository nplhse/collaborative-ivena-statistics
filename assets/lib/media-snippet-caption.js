import { escapeHtml } from '../js/geo-map/escapeHtml.js';

/**
 * Adds a caption to an image snippet of the media library, as the last element of its figure (#2551).
 *
 * The caption is plain text without classes: the rich-text sanitizer allows none on figcaption, and
 * `.page-content-image figcaption` styles it.
 *
 * @param {string} snippet the figure of MediaImageFigureHtmlBuilder
 * @param {string} caption
 * @returns {string}
 */
export function withCaption(snippet, caption) {
    const text = caption.trim();
    const end = snippet.lastIndexOf('</figure>');
    if (text === '' || end === -1) {
        return snippet;
    }

    return `${snippet.slice(0, end)}<figcaption>${escapeHtml(text)}</figcaption>${snippet.slice(end)}`;
}
