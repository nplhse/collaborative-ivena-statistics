import { Controller } from '@hotwired/stimulus';
import { registerExportableChart } from '../lib/chart-export-registry.js';
import { formatShare } from '../lib/format-number.js';
import { loadApexCharts } from '../lib/load-apexcharts.js';

/* stimulusFetch: 'lazy' */
export default class extends Controller {
    static values = {
        payload: Object,
    };

    static targets = ['originBarChart'];

    connect() {
        this.instances = [];
        this._renderGeneration = (this._renderGeneration ?? 0) + 1;
        void this.renderAll(this._renderGeneration);
    }

    disconnect() {
        this._renderGeneration = (this._renderGeneration ?? 0) + 1;
        this.instances.forEach((chart) => chart.destroy());
        this.instances = [];
    }

    async renderAll(generation) {
        const ApexCharts = await loadApexCharts();
        if (generation !== this._renderGeneration) {
            return;
        }

        const payload = this.payloadValue ?? {};

        if (this.hasOriginBarChartTarget && payload.originBar?.labels?.length) {
            this.renderHorizontalBar(
                ApexCharts,
                this.originBarChartTarget,
                payload.originBar,
                generation,
            );
        }
    }

    renderHorizontalBar(ApexCharts, element, data, generation) {
        if (generation !== this._renderGeneration || !element) {
            return;
        }

        const percents = Array.isArray(data.percents) ? data.percents : [];
        const percentFormatter = (value) => formatShare(Number(value));
        const axisFormatter = (value) =>
            formatShare(Number(value), undefined, { dropZeroFraction: true });

        const chart = new ApexCharts(element, {
            chart: {
                type: 'bar',
                height: Math.max(220, (data.labels?.length ?? 0) * 28),
                toolbar: { show: false },
                fontFamily: 'inherit',
            },
            series: [{ name: '', data: percents }],
            colors: ['#206bc4'],
            xaxis: {
                categories: data.labels ?? [],
                min: 0,
                max: 100,
                tickAmount: 4,
                labels: { formatter: axisFormatter },
            },
            plotOptions: {
                bar: { horizontal: true, barHeight: '70%' },
            },
            yaxis: {
                labels: {
                    maxWidth: 96,
                    trim: true,
                    style: { fontSize: '11px' },
                },
            },
            tooltip: {
                y: { formatter: percentFormatter },
            },
            grid: {
                padding: { left: 4, right: 8 },
            },
            dataLabels: { enabled: false },
        });

        chart.render();
        registerExportableChart(element, chart);
        this.instances.push(chart);
    }
}
