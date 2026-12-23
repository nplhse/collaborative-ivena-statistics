import { escapeHtml } from './escapeHtml.js';

/** Shows the translated text in place of the map; the technical detail goes to the browser console only. */
export function renderMapError(container, text, error) {
    console.error(error);
    container.innerHTML = `<div class="alert alert-warning mb-0" role="alert">${escapeHtml(text)}</div>`;
}
