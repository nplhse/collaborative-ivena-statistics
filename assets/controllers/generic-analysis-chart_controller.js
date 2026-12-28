import { Controller } from '@hotwired/stimulus';
import { registerExportableChart } from '../lib/chart-export-registry.js';
import { chartColors, LIGHT_CHART_COLORS } from '../lib/chart-colors.js';
import { onThemeChange } from '../lib/chart-theme.js';
import { loadApexCharts } from '../lib/load-apexcharts.js';
import {
    buildAnalysisChartExportOptions,
    buildAnalysisChartOptions,
    resolveAnalysisChartFontFamily,
} from '../lib/build-analysis-chart-options.js';
import { toggleHiddenCellLegend } from '../lib/build-heatmap-series.js';
import { downloadChartPng, exportNoteIn } from '../lib/chart-png-export.js';

/* stimulusFetch: 'lazy' */
export default class extends Controller {
    static values = {
        specs: Object,
        defaultType: String,
        exportFilename: String,
        chartHeightProfile: { type: String, default: '' },
    };

    static targets = ['chart', 'typeButton'];

    connect() {
        // The chart type the user picked stays; only the colours are rebuilt (#1320).
        this.stopThemeWatch = onThemeChange(this.element, () => {
            this._renderGeneration = (this._renderGeneration ?? 0) + 1;
            void this.render(this._renderGeneration);
        });
        this.instance = null;
        this._renderGeneration = (this._renderGeneration ?? 0) + 1;
        this.currentType = this.defaultTypeValue || '';
        void this.render(this._renderGeneration);
    }

    specsValueChanged() {
        this._renderGeneration = (this._renderGeneration ?? 0) + 1;
        void this.render(this._renderGeneration);
    }

    defaultTypeValueChanged() {
        this.currentType = this.defaultTypeValue || '';
        this.updateActiveButtons();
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

    selectType(event) {
        const button = event.currentTarget;
        if (!(button instanceof HTMLButtonElement)) {
            return;
        }
        const type = button.dataset.chartType;
        if (!type || type === this.currentType) {
            return;
        }
        this.currentType = type;
        this.updateActiveButtons();
        this._renderGeneration = (this._renderGeneration ?? 0) + 1;
        void this.render(this._renderGeneration);
    }

    scrollToTable() {
        const table = document.querySelector('[data-testid="stats-generic-analysis-table"]');
        if (table) {
            table.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
    }

    async exportPng() {
        if (!this.instance || !this.hasChartTarget) {
            return;
        }

        const spec = this.currentSpec();
        const exportTitle = (this.exportFilenameValue || '').trim();
        // The PNG export is always light: it is shared outside the app, on white backgrounds.
        const exportOptions = buildAnalysisChartExportOptions(spec ?? {}, exportTitle, {
            ...this.chartBuildOptions(),
            colors: LIGHT_CHART_COLORS,
            exportNote: exportNoteIn(this.element),
        });
        if (!exportOptions) {
            return;
        }

        try {
            await downloadChartPng({
                ApexCharts: await loadApexCharts(),
                options: exportOptions,
                width: this.chartTarget.clientWidth,
                filename: this.exportFilenameValue || 'analysis-chart',
                fontFamily: resolveAnalysisChartFontFamily(),
            });
        } catch (error) {
            console.error('[generic-analysis-chart] PNG export failed', error);
        }
    }

    updateActiveButtons() {
        if (!this.hasTypeButtonTarget) {
            return;
        }
        for (const button of this.typeButtonTargets) {
            const isActive = button.dataset.chartType === this.currentType;
            button.classList.toggle('active', isActive);
            button.setAttribute('aria-pressed', isActive ? 'true' : 'false');
        }
    }

    async render(generation) {
        if (!this.hasChartTarget) {
            return;
        }

        const spec = this.currentSpec();
        const options = buildAnalysisChartOptions(spec, this.chartBuildOptions());
        if (!options) {
            if (this.instance) {
                this.instance.destroy();
                this.instance = null;
            }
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
        this.instance.render().catch((err) => console.error('[generic-analysis-chart]', err));
        registerExportableChart(this.chartTarget, this.instance);
        toggleHiddenCellLegend(this.chartTarget, spec.matrix ?? []);
    }

    chartBuildOptions() {
        const colors = chartColors(this.element);
        const profile = (this.chartHeightProfileValue || '').trim();
        if (profile === '') {
            return { colors };
        }

        return { chartHeightProfile: profile, colors };
    }

    currentSpec() {
        const specs = this.specsValue;
        if (!specs || typeof specs !== 'object') {
            return null;
        }
        const type = this.currentType || this.defaultTypeValue;
        if (type && specs[type]) {
            return specs[type];
        }
        const keys = Object.keys(specs);
        if (keys.length === 0) {
            return null;
        }
        return specs[keys[0]];
    }
}
