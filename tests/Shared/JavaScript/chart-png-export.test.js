// Tests of the chart PNG export helpers (#2356). Run with `npm run test:js`.
//
// The image is always light: the dark data colours of chart-colors.js become the light ones, everything else stays.
// The export options add the title and the context line above the chart and make room for them.
import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import { DARK_CHART_COLORS, LIGHT_CHART_COLORS } from '../../../assets/lib/chart-colors.js';
import {
    EXPORTABLE_CHANGED_EVENT,
    exportableChartIn,
    registerExportableChart,
    unregisterExportableChart,
} from '../../../assets/lib/chart-export-registry.js';
import {
    buildChartExportOptions,
    formatExportContext,
    withLightColors,
} from '../../../assets/lib/chart-png-export.js';

describe('withLightColors', () => {
    it('replaces the dark data colours and keeps every other value', () => {
        const formatter = (value) => `${value} cases`;
        const options = {
            colors: ['#206bc4', DARK_CHART_COLORS.neutralSeries],
            plotOptions: {
                heatmap: {
                    colorScale: {
                        ranges: [{ from: 0, to: 0, color: DARK_CHART_COLORS.emptyCell }],
                    },
                },
            },
            stroke: { colors: [DARK_CHART_COLORS.surface.toUpperCase()] },
            tooltip: { y: { formatter } },
            chart: { height: 240 },
        };

        const light = withLightColors(options);

        assert.deepEqual(light.colors, ['#206bc4', LIGHT_CHART_COLORS.neutralSeries]);
        assert.equal(
            light.plotOptions.heatmap.colorScale.ranges[0].color,
            LIGHT_CHART_COLORS.emptyCell,
        );
        assert.deepEqual(light.stroke.colors, [LIGHT_CHART_COLORS.surface]);
        assert.equal(light.tooltip.y.formatter, formatter);
        assert.equal(light.chart.height, 240);
    });

    it('does not change the options of the chart on the page', () => {
        const options = { colors: [DARK_CHART_COLORS.neutralSeries] };

        withLightColors(options);

        assert.deepEqual(options.colors, [DARK_CHART_COLORS.neutralSeries]);
    });
});

describe('buildChartExportOptions', () => {
    it('adds title and context line, 52 + 22 px for them, and switches off animation and toolbar', () => {
        const options = buildChartExportOptions(
            {
                chart: {
                    type: 'line',
                    height: 240,
                    fontFamily: 'inherit',
                    toolbar: { show: true },
                },
            },
            {
                title: ' Cases over time ',
                subtitle: 'Public · Last 12 months',
                fontFamily: 'Inter',
            },
        );

        assert.equal(options.chart.height, 240 + 52 + 22);
        assert.equal(options.chart.type, 'line');
        assert.equal(options.chart.fontFamily, 'Inter');
        assert.deepEqual(options.chart.toolbar, { show: false });
        assert.deepEqual(options.chart.animations, { enabled: false });
        assert.equal(options.title.text, 'Cases over time');
        assert.deepEqual(options.subtitle.text, ['Public · Last 12 months']);
    });

    it('takes the rendered height when the options give none, and leaves out an empty title', () => {
        const options = buildChartExportOptions({ chart: { type: 'heatmap' } }, { height: 300 });

        assert.equal(options.chart.height, 300);
        assert.equal(options.title, undefined);
        assert.equal(options.subtitle, undefined);
    });
});

describe('formatExportContext', () => {
    const date = new Date(Date.UTC(2026, 11, 9, 12));

    it("joins the page context and the export date in the reader's language", () => {
        assert.equal(
            formatExportContext('Public · Last 12 months', 'Created on {date}', date, 'en'),
            'Public · Last 12 months · Created on Dec 9, 2026',
        );
        assert.equal(
            formatExportContext('Öffentlich · Letzte 12 Monate', 'Erstellt am {date}', date, 'de'),
            'Öffentlich · Letzte 12 Monate · Erstellt am 09.12.2026',
        );
    });

    it('puts the note of the legend on its own line', () => {
        assert.equal(
            formatExportContext('Public', 'Created on {date}', date, 'en', 'darker = more'),
            'Public · Created on Dec 9, 2026\ndarker = more',
        );
    });

    it('works without a page context', () => {
        assert.equal(
            formatExportContext('', 'Created on {date}', date, 'en'),
            'Created on Dec 9, 2026',
        );
    });
});

describe('chart export registry', () => {
    /** A minimal element: the registry reads and sets one attribute, searches below the root and dispatches events. */
    function element(children = []) {
        const attributes = new Set();
        const events = [];

        return {
            events,
            hasAttribute: (name) => attributes.has(name),
            setAttribute: (name) => attributes.add(name),
            removeAttribute: (name) => attributes.delete(name),
            dispatchEvent: (event) => events.push(event),
            querySelectorAll: () =>
                children.filter((child) => child.hasAttribute('data-chart-exportable')),
        };
    }

    it('finds the chart registered for an element inside the card, and the latest one after a re-render', () => {
        const chartElement = element();
        const card = element([element(), chartElement]);
        const first = { id: 1 };
        const second = { id: 2 };

        assert.equal(exportableChartIn(card), null);
        registerExportableChart(chartElement, first);
        assert.equal(exportableChartIn(card), first);
        registerExportableChart(chartElement, second);
        assert.equal(exportableChartIn(card), second);
    });

    it('tells the card when a chart comes or goes, so the download action shows only with a chart', () => {
        const chartElement = element();
        const card = element([chartElement]);

        registerExportableChart(chartElement, { id: 1 });
        unregisterExportableChart(chartElement);

        assert.equal(exportableChartIn(card), null);
        assert.deepEqual(
            chartElement.events.map((event) => [event.type, event.bubbles]),
            [
                [EXPORTABLE_CHANGED_EVENT, true],
                [EXPORTABLE_CHANGED_EVENT, true],
            ],
        );
    });
});

describe('buildExportFilename', () => {
    it('keeps the words of a German title readable', async () => {
        const { buildExportFilename } = await import('../../../assets/lib/download-data-uri.js');

        assert.match(
            buildExportFilename('Verteilung der Fälle Öffentlich · Größe', 'png'),
            /^verteilung-der-faelle-oeffentlich-groesse-\d{4}-\d{2}-\d{2}\.png$/,
        );
        assert.match(buildExportFilename('', 'png'), /^analysis-export-\d{4}-\d{2}-\d{2}\.png$/);
    });
});
