// Tests of the Sentry browser SDK loader (#974). Run with `npm run test:js`.
import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import {
    buildSentryOptions,
    readSentryConfig,
    scrubEvent,
    scrubPath,
    scrubSpan,
    scrubUrl,
    spanName,
    startSentryBrowser,
} from '../../../assets/lib/sentry-browser.js';

const ORIGIN = 'https://stats.example';
const CONFIG = {
    dsn: 'https://public@o1.ingest.de.sentry.io/42',
    tunnel: '/monitoring/tunnel',
    environment: 'beta',
    release: '0.4.0',
    tracesSampleRate: 0.1,
    userId: 7,
    route: 'app_stats_dashboard',
};

function fakeDocument(content) {
    const listeners = {};
    return {
        content,
        querySelector(selector) {
            if (selector !== 'meta[name="sentry-browser"]' || this.content === null) {
                return null;
            }
            return { getAttribute: () => this.content };
        },
        addEventListener(type, listener) {
            listeners[type] = listener;
        },
        dispatch(type) {
            listeners[type]?.();
        },
    };
}

function fakeWindow(pathname = '/statistics/') {
    return { location: { origin: ORIGIN, pathname } };
}

function fakeSdk(rootOp = 'navigation') {
    const calls = { init: [], setUser: [], closed: 0, renamed: [], navigations: [] };
    const navigation = { op: rootOp };
    const client = { close: () => ++calls.closed };
    return {
        calls,
        activeOp: 'navigation',
        init: (options) => calls.init.push(options),
        setUser: (user) => calls.setUser.push(user),
        browserTracingIntegration: (options) => ({ name: 'BrowserTracing', options }),
        getClient() {
            return client;
        },
        startBrowserTracingNavigationSpan: (forClient, options) => {
            assert.equal(forClient, client);
            calls.navigations.push(options.name);
        },
        getActiveSpan() {
            return navigation;
        },
        getRootSpan: (span) => span,
        // The shape of @sentry/browser 11: no `op`, the operation is the attribute `sentry.op`.
        spanToJSON: (span) => ({ name: 'navigation', attributes: { 'sentry.op': span.op } }),
        updateSpanName: (span, name) => calls.renamed.push(name),
    };
}

describe('sentry browser: settings', () => {
    it('reads the settings of the meta tag', () => {
        assert.deepEqual(readSentryConfig(fakeDocument(JSON.stringify(CONFIG))), CONFIG);
    });

    it('has no settings without meta tag, with invalid JSON or without DSN', () => {
        assert.equal(readSentryConfig(fakeDocument(null)), null);
        assert.equal(readSentryConfig(fakeDocument('{')), null);
        assert.equal(readSentryConfig(fakeDocument(JSON.stringify({ ...CONFIG, dsn: '' }))), null);
    });
});

describe('sentry browser: scrubbing', () => {
    it('replaces ids, tokens and the username in paths', () => {
        assert.equal(
            scrubPath('/statistics/insights/hospital/12'),
            '/statistics/insights/hospital/:id',
        );
        assert.equal(
            scrubPath('/explore/allocation/0196b2a4-7c1e-7d2a-9a7b-0c1d2e3f4a5b'),
            '/explore/allocation/:id',
        );
        assert.equal(scrubPath('/explore/user/jdoe/activity'), '/explore/user/:person/activity');
        assert.equal(scrubPath('/statistics/'), '/statistics/');
    });

    it('drops query string and fragment and keeps relative URLs relative', () => {
        assert.equal(
            scrubUrl(`${ORIGIN}/statistics/?hospital=3&token=x#top`, ORIGIN),
            `${ORIGIN}/statistics/`,
        );
        assert.equal(scrubUrl('/import/12/status?x=1', ORIGIN), '/import/:id/status');
        assert.equal(scrubUrl('data:image/png;base64,AAA', ORIGIN), 'data:image/png;base64,AAA');
        assert.equal(scrubUrl(undefined, ORIGIN), undefined);
    });

    it('scrubs request, breadcrumbs, spans and trace data of an event', () => {
        const event = scrubEvent(
            {
                request: {
                    url: `${ORIGIN}/explore/user/jdoe?tab=1`,
                    query_string: 'tab=1',
                    headers: { Referer: `${ORIGIN}/login?_target_path=/x`, 'User-Agent': 'UA' },
                },
                breadcrumbs: [
                    {
                        category: 'navigation',
                        data: { from: '/statistics/?a=1', to: '/explore/user/jdoe' },
                    },
                    {
                        category: 'fetch',
                        data: { url: '/statistics/insights/hospital/3?p=2', method: 'GET' },
                    },
                ],
                spans: [
                    {
                        description: `GET ${ORIGIN}/import/5/status?x=1`,
                        data: { 'http.query': '?x=1', 'url.full': `${ORIGIN}/import/5/status?x=1` },
                    },
                ],
                contexts: { trace: { data: { 'url.full': `${ORIGIN}/statistics/?h=1` } } },
            },
            ORIGIN,
        );

        assert.equal(event.request.url, `${ORIGIN}/explore/user/:person`);
        assert.equal(event.request.query_string, undefined);
        assert.deepEqual(event.request.headers, { 'User-Agent': 'UA' });
        assert.deepEqual(event.breadcrumbs[0].data, {
            from: '/statistics/',
            to: '/explore/user/:person',
        });
        assert.deepEqual(event.breadcrumbs[1].data, {
            url: '/statistics/insights/hospital/:id',
            method: 'GET',
        });
        assert.equal(event.spans[0].description, `GET ${ORIGIN}/import/:id/status`);
        assert.deepEqual(event.spans[0].data, { 'url.full': `${ORIGIN}/import/:id/status` });
        assert.deepEqual(event.contexts.trace.data, { 'url.full': `${ORIGIN}/statistics/` });
    });

    it('scrubs the attributes and the name of a streamed span (#2624)', () => {
        assert.deepEqual(
            scrubSpan(
                {
                    name: 'GET /explore/user/jdoe?tab=imports',
                    attributes: {
                        'url.full': `${ORIGIN}/explore/user/jdoe?tab=imports#top`,
                        'url.path': '/explore/user/jdoe',
                        'url.query': 'tab=imports',
                        'sentry.op': 'pageload',
                        'http.response.status_code': 200,
                    },
                },
                ORIGIN,
            ),
            {
                name: 'GET /explore/user/:person',
                attributes: {
                    'url.full': `${ORIGIN}/explore/user/:person`,
                    'url.path': '/explore/user/:person',
                    'sentry.op': 'pageload',
                    'http.response.status_code': 200,
                },
            },
        );
    });

    it('scrubs a standalone span (Web Vitals)', () => {
        assert.deepEqual(
            scrubSpan(
                {
                    description: '/statistics/top-lists/12',
                    data: { 'url.full': `${ORIGIN}/x?y=1` },
                },
                ORIGIN,
            ),
            {
                description: '/statistics/top-lists/:id',
                data: { 'url.full': `${ORIGIN}/x` },
            },
        );
    });

    it('names page loads after the route, else after the scrubbed path', () => {
        assert.equal(spanName('app_stats_dashboard', '/statistics/'), 'app_stats_dashboard');
        assert.equal(spanName(null, '/explore/user/jdoe'), '/explore/user/:person');
    });
});

describe('sentry browser: options', () => {
    const sdk = fakeSdk();
    const options = buildSentryOptions(CONFIG, sdk, fakeWindow());

    it('sends through the tunnel without personal data by default', () => {
        assert.equal(options.tunnel, '/monitoring/tunnel');
        assert.equal(options.sendDefaultPii, false);
        assert.equal(options.tracesSampleRate, 0.1);
        assert.equal('replaysSessionSampleRate' in options, false);
    });

    it('propagates traces only to the own origin and keeps only its errors', () => {
        const [absolute, relative] = options.tracePropagationTargets;
        assert.ok(absolute.test(`${ORIGIN}/statistics/`));
        assert.ok(relative.test('/statistics/'));
        assert.ok(!absolute.test('https://other.example/'));
        assert.ok(!relative.test('//other.example/'));
        assert.ok(options.allowUrls[0].test(`${ORIGIN}/assets/app-abc.js`));
        assert.ok(!options.allowUrls[0].test('chrome-extension://x/y.js'));
    });

    it('adds browser tracing and drops release health sessions', () => {
        const integrations = options.integrations([
            { name: 'Breadcrumbs' },
            { name: 'BrowserSession' },
        ]);

        assert.deepEqual(
            integrations.map((integration) => integration.name),
            ['Breadcrumbs', 'BrowserTracing'],
        );
        const { beforeStartSpan, instrumentNavigation } = integrations[1].options;
        assert.equal(instrumentNavigation, false, 'Turbo visits start the navigation');
        assert.equal(
            beforeStartSpan({ op: 'pageload', name: '/statistics/' }).name,
            'app_stats_dashboard',
        );
        assert.equal(
            beforeStartSpan({ op: 'navigation', name: '/explore/user/jdoe' }).name,
            'navigation',
        );
    });
});

describe('sentry browser: requests outside a page load or navigation', () => {
    function shouldCreateSpanForRequest(sdk) {
        const [tracing] = buildSentryOptions(CONFIG, sdk, fakeWindow()).integrations([]);

        return tracing.options.shouldCreateSpanForRequest(`${ORIGIN}/statistics/`);
    }

    it('measures a request inside a page load or navigation', () => {
        assert.equal(shouldCreateSpanForRequest(fakeSdk()), true);
    });

    it('measures no request without one, such as a prefetch or a submitted form (#2586)', () => {
        assert.equal(
            shouldCreateSpanForRequest({ ...fakeSdk(), getActiveSpan: () => undefined }),
            false,
        );
    });
});

describe('sentry browser: start', () => {
    it('loads nothing without settings', async () => {
        let loaded = false;

        const started = await startSentryBrowser(fakeWindow(), fakeDocument(null), async () => {
            loaded = true;
        });

        assert.equal(started, false);
        assert.equal(loaded, false);
    });

    it('never breaks the page when the SDK cannot be loaded', async () => {
        const started = await startSentryBrowser(
            fakeWindow(),
            fakeDocument(JSON.stringify(CONFIG)),
            async () => {
                throw new Error('blocked');
            },
        );

        assert.equal(started, false);
    });

    it('starts the SDK with the numeric user id only', async () => {
        const sdk = fakeSdk();

        const started = await startSentryBrowser(
            fakeWindow(),
            fakeDocument(JSON.stringify(CONFIG)),
            async () => sdk,
        );

        assert.equal(started, true);
        assert.equal(sdk.calls.init.length, 1);
        assert.deepEqual(sdk.calls.setUser, [{ id: '7' }]);
    });

    it('names a Turbo navigation after the new route and stops when the new page has no settings', async () => {
        const sdk = fakeSdk();
        const doc = fakeDocument(JSON.stringify(CONFIG));
        await startSentryBrowser(fakeWindow('/statistics/top-lists'), doc, async () => sdk);

        doc.content = JSON.stringify({ ...CONFIG, route: 'app_stats_top_lists' });
        doc.dispatch('turbo:load');
        doc.content = null;
        doc.dispatch('turbo:load');

        assert.deepEqual(sdk.calls.renamed, ['app_stats_top_lists']);
        assert.equal(sdk.calls.closed, 1);
    });

    it('starts a navigation on a Turbo visit, before the page is fetched, until the measurement stops', async () => {
        const sdk = fakeSdk();
        const doc = fakeDocument(JSON.stringify(CONFIG));
        await startSentryBrowser(fakeWindow(), doc, async () => sdk);

        doc.dispatch('turbo:visit');
        doc.content = null;
        doc.dispatch('turbo:load');
        doc.dispatch('turbo:visit');

        assert.deepEqual(sdk.calls.navigations, ['navigation']);
    });

    it('leaves a running page load alone on a Turbo load', async () => {
        const sdk = fakeSdk('pageload');
        const doc = fakeDocument(JSON.stringify(CONFIG));
        await startSentryBrowser(fakeWindow('/statistics/top-lists'), doc, async () => sdk);

        doc.dispatch('turbo:load');

        assert.deepEqual(sdk.calls.renamed, []);
    });
});
