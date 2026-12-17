import { Controller } from '@hotwired/stimulus';
import { isolatedPointMarkers, lineMarkers } from '../lib/chart-markers.js';
import { applyChartNonce, loadApexCharts } from '../lib/load-apexcharts.js';
import { needsOwnMauAxis, usageTrendYAxes } from '../lib/usage-trend-axes.js';

const COLORS = ['#206bc4', '#2fb344', '#ae3ec9'];
const SERIES = ['dau', 'wau', 'mau'];

/**
 * Daily, weekly and monthly users on the admin dashboard (#1322), per day, calendar week or calendar month (#2656). Days without a counted value are null
 * and leave a gap; a value without neighbours gets its own marker so it stays visible. When MAU outgrows DAU and WAU,
 * it gets its own axis on the right (#2112).
 */
/* stimulusFetch: 'lazy' */
export default class extends Controller {
    static values = {
        chart: Object,
        labels: Object,
    };

    static targets = ['chart'];

    connect() {
        this.chartInstance = null;
        this._renderGeneration = (this._renderGeneration ?? 0) + 1;
        void this.renderChart(this._renderGeneration);
    }

    disconnect() {
        this._renderGeneration = (this._renderGeneration ?? 0) + 1;
        if (this.chartInstance) {
            this.chartInstance.destroy();
            this.chartInstance = null;
        }
    }

    async renderChart(generation) {
        if (!this.hasChartTarget || !this.chartValue) {
            return;
        }

        const ApexCharts = await loadApexCharts();
        if (generation !== this._renderGeneration || !this.hasChartTarget) {
            return;
        }

        this.chartInstance = new ApexCharts(this.chartTarget, applyChartNonce(this.buildOptions()));
        await this.chartInstance.render();
    }

    buildOptions() {
        const data = this.chartValue;
        const labels = data.labels ?? [];
        const names = this.labelsValue ?? {};
        const seriesNames = Object.fromEntries(
            SERIES.map((key) => [key, names[key] ?? key.toUpperCase()]),
        );
        // A week has no MAU and a month no WAU (#2656); the chart draws only the series it gets.
        const keys = SERIES.filter((key) => Array.isArray(data[key]));
        const series = keys.map((key) => ({ name: seriesNames[key], data: data[key] }));
        const colors = keys.map((key) => COLORS[SERIES.indexOf(key)]);
        const ownMauAxis = needsOwnMauAxis(data);
        // Averages of a week or month keep one decimal.
        const formatCount = (value) =>
            value.toLocaleString(undefined, { maximumFractionDigits: 1 });
        const mauLegend = `${seriesNames.mau} (${names.rightAxis ?? 'right axis'})`;

        return {
            chart: {
                type: 'line',
                height: 280,
                toolbar: { show: false },
                zoom: { enabled: false },
                fontFamily: 'inherit',
                background: 'transparent',
            },
            series,
            colors,
            stroke: { width: 2, curve: 'straight' },
            markers: lineMarkers(labels.length, { discrete: isolatedPointMarkers(series, colors) }),
            dataLabels: { enabled: false },
            xaxis: {
                categories: labels,
                tickAmount: 15,
                labels: { rotate: -45, hideOverlappingLabels: true, style: { fontSize: '11px' } },
            },
            yaxis: usageTrendYAxes(data, seriesNames, formatCount),
            legend: {
                show: true,
                position: 'top',
                horizontalAlign: 'right',
                fontSize: '12px',
                // Keep the series order: grouped by axis, ApexCharts would list WAU first.
                clusterGroupedSeries: false,
                // The legend names the axis of MAU while it has its own; the tooltip keeps the plain names.
                formatter: (name) => (ownMauAxis && name === seriesNames.mau ? mauLegend : name),
            },
            grid: { strokeDashArray: 4 },
            tooltip: {
                shared: true,
                intersect: false,
                y: {
                    formatter: (value) =>
                        value === null || value === undefined ? '–' : formatCount(value),
                },
            },
        };
    }
}
