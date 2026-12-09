/**
 * Writes text to the clipboard, with an HTML version next to it when one is given (#2395), so mail programs that
 * keep formatting get it and all others get the plain text.
 *
 * Returns 'rich' (HTML and plain text), 'plain' (plain text only) or 'failed'; the caller can then fall back to
 * document.execCommand('copy'). The environment is a parameter so tests can pass a fake one.
 *
 * @param {{text: string, html?: ?string}} content
 * @param {{navigator?: object, ClipboardItem?: Function, Blob?: Function}} env
 * @returns {Promise<'rich'|'plain'|'failed'>}
 */
export async function writeClipboard({ text, html = null }, env = globalThis) {
    const clipboard = env.navigator?.clipboard;

    if (
        null !== html &&
        typeof clipboard?.write === 'function' &&
        typeof env.ClipboardItem === 'function' &&
        typeof env.Blob === 'function'
    ) {
        try {
            await clipboard.write([
                new env.ClipboardItem({
                    'text/html': new env.Blob([html], { type: 'text/html' }),
                    'text/plain': new env.Blob([text], { type: 'text/plain' }),
                }),
            ]);

            return 'rich';
        } catch {
            // Some browsers refuse text/html; the plain text below still works.
        }
    }

    if (typeof clipboard?.writeText === 'function') {
        try {
            await clipboard.writeText(text);

            return 'plain';
        } catch {
            return 'failed';
        }
    }

    return 'failed';
}
