/**
 * Sentry browser SDK (#974, docs/05-operations/observability-sentry.md#browser-sdk): JavaScript errors, page loads,
 * Turbo navigations and Web Vitals of signed-in users who agreed to the error and performance measurement.
 *
 * The server renders `<meta name="sentry-browser">` only for them (SentryBrowserExtension); without it nothing is
 * loaded. Everything goes through the application's tunnel, so Sentry never sees the visitor's IP address. Page loads
 * continue the trace of their request (`sentry-trace` and `baggage` meta tags), and requests to the own origin carry
 * the trace headers, so browser and server spans end up in one trace. No Session Replay, no feedback widget.
 *
 * Privacy: transactions are named after the Symfony route, not the URL. URLs lose their query string and fragment,
 * and path segments that can identify an object or a person (numbers, UUIDs, long tokens, the username in
 * `/explore/user/...`) become placeholders.
 */

const CONFIG_META = 'meta[name="sentry-browser"]';

/** Browser noise that says nothing about the application. */
const IGNORED_ERRORS = [
    'ResizeObserver loop limit exceeded',
    'ResizeObserver loop completed with undelivered notifications',
    'Non-Error promise rejection captured',
];

/** Path segments directly after these name a person, not a page. */
const PERSON_SEGMENTS = ['user', 'users'];

/**
 * @param {Document} doc
 * @returns {{dsn: string, tunnel: string, environment: string, release: string, tracesSampleRate: number, userId: number, route: string|null}|null}
 */
export function readSentryConfig(doc) {
    const meta = doc.querySelector(CONFIG_META);
    if (!meta) {
        return null;
    }

    try {
        const config = JSON.parse(meta.getAttribute('content') ?? '');

        return config && typeof config.dsn === 'string' && config.dsn !== '' ? config : null;
    } catch {
        return null;
    }
}

/**
 * @param {string} segment
 * @param {string|undefined} previous
 * @returns {string}
 */
function scrubSegment(segment, previous) {
    if (segment === '') {
        return segment;
    }
    if (previous !== undefined && PERSON_SEGMENTS.includes(previous.toLowerCase())) {
        return ':person';
    }
    if (/\d/.test(segment) || segment.length >= 20) {
        return ':id';
    }

    return segment;
}

/**
 * Path without the segments that can identify an object or a person.
 *
 * @param {string} path
 * @returns {string}
 */
export function scrubPath(path) {
    const segments = path.split('/');

    return segments.map((segment, index) => scrubSegment(segment, segments[index - 1])).join('/');
}

/**
 * URL without query string and fragment, with a scrubbed path. Values that are no URL are returned unchanged.
 *
 * @param {unknown} value
 * @param {string} base origin for relative URLs
 * @returns {unknown}
 */
export function scrubUrl(value, base) {
    if (typeof value !== 'string' || value === '') {
        return value;
    }

    let url;
    try {
        url = new URL(value, base);
    } catch {
        return value;
    }
    if (url.protocol !== 'http:' && url.protocol !== 'https:') {
        return value;
    }

    const path = scrubPath(url.pathname);
    const relative = !/^[a-z][a-z0-9+.-]*:/i.test(value);

    return relative ? path : `${url.origin}${path}`;
}

/** Keys whose values are URLs (or paths) in breadcrumbs, span data and span attributes. */
const URL_KEYS = ['url', 'from', 'to', 'http.url', 'url.full', 'url.path', 'http.request.url'];

/** Keys that hold only a query string or fragment. */
const DROPPED_KEYS = ['http.query', 'http.fragment', 'url.query', 'url.fragment'];

/**
 * @param {Record<string, unknown>|undefined} data
 * @param {string} base
 * @returns {Record<string, unknown>|undefined}
 */
function scrubData(data, base) {
    if (!data || typeof data !== 'object') {
        return data;
    }

    const scrubbed = { ...data };
    for (const key of URL_KEYS) {
        if (key in scrubbed) {
            scrubbed[key] = scrubUrl(scrubbed[key], base);
        }
    }
    for (const key of DROPPED_KEYS) {
        delete scrubbed[key];
    }

    return scrubbed;
}

/**
 * @template {{request?: {url?: string, query_string?: unknown, headers?: Record<string, string>}, breadcrumbs?: Array<{data?: Record<string, unknown>}>, spans?: Array<{data?: Record<string, unknown>, description?: string}>, contexts?: {trace?: {data?: Record<string, unknown>}}}} T
 * @param {T} event
 * @param {string} base
 * @returns {T}
 */
export function scrubEvent(event, base) {
    if (event.request) {
        event.request.url = /** @type {string|undefined} */ (scrubUrl(event.request.url, base));
        delete event.request.query_string;
        if (event.request.headers) {
            delete event.request.headers.Referer;
            delete event.request.headers.referer;
        }
    }
    if (Array.isArray(event.breadcrumbs)) {
        event.breadcrumbs = event.breadcrumbs.map((crumb) => ({
            ...crumb,
            data: scrubData(crumb.data, base),
        }));
    }
    if (Array.isArray(event.spans)) {
        event.spans = event.spans.map((span) => scrubSpan(span, base));
    }
    if (event.contexts?.trace?.data) {
        event.contexts.trace.data = scrubData(event.contexts.trace.data, base);
    }

    return event;
}

/**
 * URLs in a span description or name, such as "GET https://..." or a URL alone.
 *
 * @param {string} text
 * @param {string} base
 * @returns {string}
 */
function scrubSpanText(text, base) {
    return text
        .split(' ')
        .map((part) =>
            /^(https?:\/\/|\/)/.test(part) ? /** @type {string} */ (scrubUrl(part, base)) : part,
        )
        .join(' ');
}

/**
 * Scrubs a span in both shapes: a span with `data` and `description`, and a streamed span (`traceLifecycle:
 * 'stream'`, the default of SDK 11) with `attributes` and `name` (#2624).
 *
 * @template {{data?: Record<string, unknown>, description?: string, attributes?: Record<string, unknown>, name?: string}} S
 * @param {S} span
 * @param {string} base
 * @returns {S}
 */
export function scrubSpan(span, base) {
    const scrubbed = { ...span };
    if ('data' in span) {
        scrubbed.data = scrubData(span.data, base);
    }
    if ('attributes' in span) {
        scrubbed.attributes = scrubData(span.attributes, base);
    }
    if (typeof scrubbed.description === 'string') {
        scrubbed.description = scrubSpanText(scrubbed.description, base);
    }
    if (typeof scrubbed.name === 'string') {
        scrubbed.name = scrubSpanText(scrubbed.name, base);
    }

    return scrubbed;
}

/**
 * Name of a page load or navigation: the route, else the scrubbed path.
 *
 * @param {string|null|undefined} route
 * @param {string} path
 * @returns {string}
 */
export function spanName(route, path) {
    return typeof route === 'string' && route !== '' ? route : scrubPath(path);
}

/**
 * @param {ReturnType<typeof readSentryConfig> & object} config
 * @param {any} sdk the module `@sentry/browser`
 * @param {Window} win
 * @returns {Record<string, unknown>}
 */
export function buildSentryOptions(config, sdk, win) {
    const origin = win.location.origin;
    const escapedOrigin = origin.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');

    return {
        dsn: config.dsn,
        tunnel: config.tunnel,
        environment: config.environment,
        release: config.release,
        sendDefaultPii: false,
        sampleRate: 1.0,
        tracesSampleRate: config.tracesSampleRate,
        // Only requests to the own origin carry the trace headers.
        tracePropagationTargets: [new RegExp(`^${escapedOrigin}`), /^\/(?!\/)/],
        // Only errors from the application's own scripts, not from extensions or injected code.
        allowUrls: [new RegExp(`^${escapedOrigin}`)],
        ignoreErrors: IGNORED_ERRORS,
        // No release health sessions: one more request per page load without a question it answers.
        integrations: (defaults) => [
            ...defaults.filter((integration) => integration.name !== 'BrowserSession'),
            sdk.browserTracingIntegration({
                // A Turbo visit starts its navigation itself (startSentryBrowser), before it fetches the page, so the
                // fetch belongs to the navigation. URL changes without a visit (tabs, filters) are no navigation.
                instrumentNavigation: false,
                // A request outside a page load or navigation (a Turbo prefetch on hover, a submitted form) would be a
                // trace of its own that answers no question and counts against the quota: no span for it (#2586).
                shouldCreateSpanForRequest: () => sdk.getActiveSpan() !== undefined,
                beforeStartSpan: (options) => ({
                    ...options,
                    name:
                        options.op === 'pageload'
                            ? spanName(config.route, win.location.pathname)
                            : 'navigation',
                }),
            }),
        ],
        beforeSend: (event) => scrubEvent(event, origin),
        beforeSendTransaction: (event) => scrubEvent(event, origin),
        beforeSendSpan: (span) => scrubSpan(span, origin),
        beforeBreadcrumb: (breadcrumb) => ({
            ...breadcrumb,
            data: scrubData(breadcrumb.data, origin),
        }),
    };
}

/**
 * Starts the SDK when the page carries its settings. A Turbo visit starts a navigation; the new page then decides: its
 * route names the running navigation, and a page without settings (consent withdrawn, signed out) ends the measurement.
 *
 * @param {Window} win
 * @param {Document} doc
 * @param {() => Promise<any>} loadSdk
 * @returns {Promise<boolean>} whether the SDK was started
 */
export async function startSentryBrowser(win, doc, loadSdk) {
    const config = readSentryConfig(doc);
    if (!config) {
        return false;
    }

    let sdk;
    try {
        sdk = await loadSdk();
    } catch {
        // Measurement must never break the page.
        return false;
    }

    sdk.init(buildSentryOptions(config, sdk, win));
    sdk.setUser({ id: String(config.userId) });

    // Turbo fires turbo:visit before it fetches the next page; the URL changes only after the fetch (#2586).
    let stopped = false;
    doc.addEventListener('turbo:visit', () => {
        const client = sdk.getClient();
        if (client && !stopped) {
            sdk.startBrowserTracingNavigationSpan(client, { name: 'navigation' });
        }
    });

    doc.addEventListener('turbo:load', () => {
        const next = readSentryConfig(doc);
        if (!next) {
            stopped = true;
            sdk.getClient()?.close();

            return;
        }

        const active = sdk.getActiveSpan();
        const root = active ? sdk.getRootSpan(active) : undefined;
        // Since @sentry/browser 11 spanToJSON() has no `op`; the operation is the attribute `sentry.op` (#2584).
        if (root && sdk.spanToJSON(root).attributes?.['sentry.op'] === 'navigation') {
            sdk.updateSpanName(root, spanName(next.route, win.location.pathname));
        }
    });

    return true;
}
