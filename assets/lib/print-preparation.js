/**
 * Prepares the page for the browser's print dialog (#969). Works for the print button and for the
 * browser menu, so chart controllers need no print code of their own.
 */
const PREPARED_ATTRIBUTE = 'data-print-viewbox';
const FRAME_TIMEOUT_MS = 8000;
const PIXEL_SIZE = /^\d+(\.\d+)?(px)?$/;

/**
 * ApexCharts draws at the width of the screen. A viewBox lets print.css scale the finished SVG to the
 * paper without redrawing it, which would be too late inside beforeprint.
 */
export function fitChartsToPaper(root) {
    for (const svg of root.querySelectorAll('svg.apexcharts-svg')) {
        if (svg.hasAttribute('viewBox')) {
            continue;
        }

        const width = svg.getAttribute('width') ?? '';
        const height = svg.getAttribute('height') ?? '';
        if (!PIXEL_SIZE.test(width) || !PIXEL_SIZE.test(height)) {
            continue;
        }

        svg.setAttribute('viewBox', `0 0 ${parseFloat(width)} ${parseFloat(height)}`);
        svg.setAttribute(PREPARED_ATTRIBUTE, '');
    }
}

export function restoreChartsAfterPrint(root) {
    for (const svg of root.querySelectorAll(`svg[${PREPARED_ATTRIBUTE}]`)) {
        svg.removeAttribute('viewBox');
        svg.removeAttribute(PREPARED_ATTRIBUTE);
    }
}

/** Leaflet keeps the width of the screen. print.css needs that width to centre the map on the paper. */
export function rememberMapWidths(root) {
    for (const map of root.querySelectorAll('.leaflet-container')) {
        map.style.setProperty('--print-map-width', `${map.clientWidth}px`);
    }
}

/** Loads lazy frames below the fold, so the printout does not miss sections nobody scrolled to. */
export async function loadPendingFrames(root, timeoutMs = FRAME_TIMEOUT_MS) {
    const frames = [...root.querySelectorAll('turbo-frame[src][loading="lazy"]:not([complete])')];
    if (frames.length === 0) {
        return;
    }

    for (const frame of frames) {
        frame.setAttribute('loading', 'eager');
    }

    let timer;
    await Promise.race([
        Promise.allSettled(frames.map((frame) => frame.loaded)),
        new Promise((resolve) => {
            timer = setTimeout(resolve, timeoutMs);
        }),
    ]);
    clearTimeout(timer);
}

/**
 * Texts of the page footer in print.css (#1403). Its margin boxes only take CSS strings, so the title, the scope and the
 * period of the page are copied from the document. Read at printing, because the Analysis Explorer changes them.
 */
export function setPageFooter(root) {
    const header = root.querySelector('.print-header');
    if (!header) {
        return;
    }

    const context = root.querySelector('[data-print-context]');
    const title = root.querySelector('h1')?.textContent || root.title;
    const line = [title, context?.dataset.printContext || context?.textContent]
        .map((text) => (text ?? '').replace(/\s+/g, ' ').trim())
        .filter((text) => text !== '')
        .join(' · ');
    const style = root.documentElement.style;
    style.setProperty('--print-footer-page', cssString(line));
    style.setProperty('--print-footer-origin', cssString(header.dataset.printFooter));
    style.setProperty('--print-page-label', cssString(header.dataset.printPageLabel));
}

function cssString(text) {
    return `"${text.replace(/["\\]/g, '\\$&')}"`;
}

export function installPrintPreparation(target, root) {
    target.addEventListener('beforeprint', () => {
        fitChartsToPaper(root);
        rememberMapWidths(root);
        setPageFooter(root);
    });
    target.addEventListener('afterprint', () => restoreChartsAfterPrint(root));
}
