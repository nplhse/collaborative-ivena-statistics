import { Controller } from '@hotwired/stimulus';
import { resolveAnalysisChartFontFamily } from '../lib/build-analysis-chart-options.js';
import { exportableChartIn } from '../lib/chart-export-registry.js';
import {
    buildChartExportOptions,
    downloadChartPng,
    formatExportContext,
} from '../lib/chart-png-export.js';
import { loadApexCharts } from '../lib/load-apexcharts.js';

/**
 * Download action of a chart card (#2356): exports the chart rendered inside the card as a light PNG with the
 * title and a context line. The chart itself is drawn by the page's chart controller, which registers it
 * (chart-export-registry.js). Without a `context` value the page's scope and period are used
 * (`data-chart-export-context` of the analysis context in the page header).
 */
/* stimulusFetch: 'lazy' */
export default class extends Controller {
    static values = {
        title: String,
        context: String,
        created: String,
    };

    async download(event) {
        event?.preventDefault();
        const chart = exportableChartIn(this.element);
        if (!chart) {
            return;
        }

        const context =
            this.hasContextValue && this.contextValue
                ? this.contextValue
                : (document
                      .querySelector('[data-chart-export-context]')
                      ?.getAttribute('data-chart-export-context') ?? '');
        const locale = document.documentElement.lang || 'en';
        const subtitle = formatExportContext(context, this.createdValue, new Date(), locale);
        const fontFamily = resolveAnalysisChartFontFamily();
        const options = buildChartExportOptions(chart.opts ?? {}, {
            title: this.titleValue,
            subtitle,
            height: chart.el?.clientHeight || undefined,
            fontFamily,
        });

        try {
            await downloadChartPng({
                ApexCharts: await loadApexCharts(),
                options,
                width: chart.el?.clientWidth,
                filename: [this.titleValue, context].filter(Boolean).join(' '),
                fontFamily,
            });
        } catch (error) {
            console.error('[chart-download] PNG export failed', error);
        }
    }
}
