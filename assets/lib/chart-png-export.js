import { DARK_CHART_COLORS, LIGHT_CHART_COLORS } from './chart-colors.js';
import { ANALYSIS_CHART_FONT_FAMILY } from './build-analysis-chart-options.js';
import { buildExportFilename, downloadDataUri } from './download-data-uri.js';

/**
 * Chart download as PNG (#2356), shared by every chart card and the Analysis Explorer.
 *
 * The image is always light: it is used outside the app, on white backgrounds. Axis text, grid and borders come
 * from ApexCharts' light defaults (the app's dark CSS does not reach the exported image); the few data colours that
 * follow the colour scheme (chart-colors.js) are switched to their light values.
 */

const TITLE_COLOR = '#1e293b';
const SUBTITLE_COLOR = '#475569';
const TITLE_SPACE = 52;
const SUBTITLE_SPACE = 22;
const DEFAULT_HEIGHT = 300;
const MIN_EXPORT_WIDTH = 640;

/** Dark data colour → light data colour, case-insensitive. */
const LIGHT_FOR_DARK = new Map(
    Object.keys(DARK_CHART_COLORS).map((key) => [
        DARK_CHART_COLORS[key].toLowerCase(),
        LIGHT_CHART_COLORS[key],
    ]),
);

/**
 * Deep copy of chart options with the dark data colours replaced by the light ones. Functions (formatters) and
 * anything that is not a plain object or array are kept as they are.
 *
 * @param {unknown} value
 * @returns {unknown}
 */
export function withLightColors(value) {
    if (typeof value === 'string') {
        return LIGHT_FOR_DARK.get(value.toLowerCase()) ?? value;
    }
    if (Array.isArray(value)) {
        return value.map((item) => withLightColors(item));
    }
    if (
        value !== null &&
        typeof value === 'object' &&
        Object.getPrototypeOf(value) === Object.prototype
    ) {
        const copy = {};
        for (const [key, item] of Object.entries(value)) {
            copy[key] = withLightColors(item);
        }

        return copy;
    }

    return value;
}

/**
 * The options of a rendered chart, prepared for the image: light colours, no animation or toolbar, a real font
 * instead of `inherit`, and the title with the context line above the chart.
 *
 * @param {Record<string, any>} options the options the chart was created with (`chart.opts`)
 * @param {{ title?: string, subtitle?: string, height?: number, fontFamily?: string }} export
 * @returns {Record<string, any>}
 */
export function buildChartExportOptions(
    options,
    { title = '', subtitle = '', height, fontFamily } = {},
) {
    const light = /** @type {Record<string, any>} */ (withLightColors(options ?? {}));
    const font = fontFamily || ANALYSIS_CHART_FONT_FAMILY;
    const trimmedTitle = String(title ?? '').trim();
    const trimmedSubtitle = String(subtitle ?? '').trim();
    const baseHeight =
        typeof light.chart?.height === 'number' ? light.chart.height : (height ?? DEFAULT_HEIGHT);
    const subtitleLines = trimmedSubtitle ? trimmedSubtitle.split('\n') : [];
    const extraHeight = (trimmedTitle ? TITLE_SPACE : 0) + subtitleLines.length * SUBTITLE_SPACE;
    const chartFont =
        !light.chart?.fontFamily || light.chart.fontFamily === 'inherit'
            ? font
            : light.chart.fontFamily;

    return {
        ...light,
        chart: {
            ...(light.chart ?? {}),
            height: baseHeight + extraHeight,
            fontFamily: chartFont,
            toolbar: { show: false },
            zoom: { enabled: false },
            animations: { enabled: false },
        },
        ...(trimmedTitle
            ? {
                  title: {
                      text: trimmedTitle,
                      align: 'center',
                      margin: trimmedSubtitle ? 6 : 18,
                      style: {
                          fontFamily: font,
                          fontSize: '16px',
                          fontWeight: 600,
                          color: TITLE_COLOR,
                      },
                  },
              }
            : {}),
        ...(trimmedSubtitle
            ? {
                  subtitle: {
                      text: subtitleLines,
                      align: 'center',
                      margin: 14,
                      style: {
                          fontFamily: font,
                          fontSize: '12px',
                          fontWeight: 400,
                          color: SUBTITLE_COLOR,
                      },
                  },
              }
            : {}),
    };
}

/**
 * The notes of the visible legends inside the card (@Statistics/_heatmap_legend.html.twig): the image has no HTML
 * legend.
 *
 * @param {ParentNode} element the chart card
 * @returns {string}
 */
export function exportNoteIn(element) {
    return [...element.querySelectorAll('[data-chart-export-note]')]
        .filter((legend) => !legend.hidden)
        .map((legend) => legend.getAttribute('data-chart-export-note'))
        .join(', ');
}

/**
 * The text under the title: the page's scope and period with the date of the export, then the note on its own line,
 * because both together are wider than the image (#3377).
 *
 * @param {string} context for example "Public · Last 12 months"
 * @param {string} createdTemplate for example "Created on {date}"
 * @param {Date} date
 * @param {string} locale
 * @param {string} [note] how to read the colours, for example "lighter = less, darker = more"
 * @returns {string}
 */
export function formatExportContext(context, createdTemplate, date, locale, note = '') {
    const parts = [];
    const trimmedContext = String(context ?? '').trim();
    if (trimmedContext) {
        parts.push(trimmedContext);
    }
    const template = String(createdTemplate ?? '').trim();
    if (template) {
        const day = new Intl.DateTimeFormat(locale || 'en', { dateStyle: 'medium' }).format(date);
        parts.push(template.replace('{date}', day));
    }
    return [parts.join(' · '), String(note ?? '').trim()].filter(Boolean).join('\n');
}

/**
 * Renders the options off screen, takes the image at twice the size and downloads it.
 *
 * @param {{ ApexCharts: any, options: Record<string, any>, width?: number, filename: string, fontFamily?: string }} export
 * @returns {Promise<void>}
 */
export async function downloadChartPng({ ApexCharts, options, width, filename, fontFamily }) {
    const container = document.createElement('div');
    container.setAttribute('aria-hidden', 'true');
    container.style.position = 'fixed';
    container.style.left = '-10000px';
    container.style.top = '0';
    container.style.width = `${Math.max(width ?? 0, MIN_EXPORT_WIDTH)}px`;
    container.style.fontFamily = fontFamily || ANALYSIS_CHART_FONT_FAMILY;
    container.style.pointerEvents = 'none';
    document.body.appendChild(container);

    let chart = null;
    try {
        chart = new ApexCharts(container, options);
        await chart.render();
        await new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve)));
        const { imgURI } = await chart.dataURI({ scale: 2 });
        if (imgURI) {
            downloadDataUri(imgURI, buildExportFilename(filename || 'chart', 'png'));
        }
    } finally {
        chart?.destroy();
        container.remove();
    }
}
