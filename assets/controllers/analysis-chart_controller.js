import { Controller } from '@hotwired/stimulus';
import { registerExportableChart } from '../lib/chart-export-registry.js';
import { chartColors } from '../lib/chart-colors.js';
import { onThemeChange } from '../lib/chart-theme.js';
import { loadApexCharts } from '../lib/load-apexcharts.js';
import { buildAnalysisChartOptions } from '../lib/build-analysis-chart-options.js';

/* stimulusFetch: 'lazy' */
export default class extends Controller {
    static values = {
        spec: Object,
    };

    static targets = ['chart'];

    connect() {
        // Rebuild the chart with the data colours of the new colour scheme (#1320).
        this.stopThemeWatch = onThemeChange(this.element, () => {
            this._renderGeneration = (this._renderGeneration ?? 0) + 1;
            void this.render(this._renderGeneration);
        });
        this.instance = null;
        this._renderGeneration = (this._renderGeneration ?? 0) + 1;
        void this.render(this._renderGeneration);
    }

    disconnect() {
        this.stopThemeWatch?.();
        this.stopThemeWatch = null;
        this._renderGeneration = (this._renderGeneration ?? 0) + 1;
        if (this.instance) {
            this.instance.destroy();
            this.instance = null;
        }
    }

    async render(generation) {
        if (!this.hasChartTarget || !this.specValue) {
            return;
        }

        const options = buildAnalysisChartOptions(this.specValue, {
            colors: chartColors(this.element),
        });
        if (!options) {
            return;
        }

        const ApexCharts = await loadApexCharts();

        if (generation !== this._renderGeneration || !this.hasChartTarget) {
            return;
        }

        if (this.instance) {
            this.instance.destroy();
            this.instance = null;
        }

        this.instance = new ApexCharts(this.chartTarget, options);
        this.instance.render().catch((err) => console.error('[analysis-chart]', err));
        registerExportableChart(this.chartTarget, this.instance);
    }
}
