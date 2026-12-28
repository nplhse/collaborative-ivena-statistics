import { Controller } from '@hotwired/stimulus';
import { isolatedPointMarkers, lineMarkers } from '../lib/chart-markers.js';
import { roundStep } from '../lib/axis-steps.js';
import { formatCount, formatShare } from '../lib/format-number.js';

import { applyChartNonce, loadApexCharts } from '../lib/load-apexcharts.js';

const COLORS = ['#206bc4', '#d63939', '#f59f00'];
// Both value axes have the same number of steps, so they share the grid lines.
const AXIS_STEPS = 4;

/* stimulusFetch: 'lazy' */
export default class extends Controller {
    static values = {
        chart: Object,
        labels: Object,
        url: String,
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
        if (generation !== this._renderGeneration) {
            return;
        }

        const data = this.chartValue;
        const names = this.labelsValue ?? {};
        const labels = data.labels ?? [];
        const imported = data.importedPerDay ?? [];
        const rejected = data.rejectedPerDay ?? [];
        const rejectionRates = data.rejectionRatePerDay ?? [];

        const maxRecords = Math.max(
            0,
            ...imported.map((value, index) => value + (rejected[index] ?? 0)),
        );
        const maxRate = Math.max(0, ...rejectionRates.filter((value) => value !== null));
        const recordsStep = maxRecords === 0 ? 1 : Math.max(1, roundStep(maxRecords / AXIS_STEPS));
        const rateStep = maxRate === 0 ? 25 : Math.max(1, roundStep(maxRate / AXIS_STEPS));

        const options = applyChartNonce({
            chart: {
                type: 'line',
                height: 280,
                stacked: true,
                toolbar: { show: false },
                fontFamily: 'inherit',
                zoom: { enabled: false },
                background: 'transparent',
                events: {
                    // The chart opens the import quality page (#2113); the legend keeps toggling series.
                    click: (event) => this.openDetails(event),
                },
            },
            series: [
                { name: names.imported ?? 'Imported', type: 'column', data: imported },
                { name: names.rejected ?? 'Rejected', type: 'column', data: rejected },
                { name: names.rate ?? 'Rejection rate', type: 'line', data: rejectionRates },
            ],
            stroke: {
                width: [0, 0, 2],
                curve: 'straight',
            },
            markers: lineMarkers(labels.length, {
                discrete: isolatedPointMarkers(
                    [{ data: imported }, { data: rejected }, { data: rejectionRates }],
                    COLORS,
                    [2],
                ),
            }),
            plotOptions: {
                bar: {
                    columnWidth: labels.length > 90 ? '90%' : '60%',
                },
            },
            xaxis: {
                categories: labels,
                tickAmount: Math.min(labels.length, 15),
                labels: {
                    rotate: -45,
                    hideOverlappingLabels: true,
                    style: { fontSize: '11px' },
                },
            },
            yaxis: [
                {
                    seriesName: [names.imported ?? 'Imported', names.rejected ?? 'Rejected'],
                    min: 0,
                    max: AXIS_STEPS * recordsStep,
                    tickAmount: AXIS_STEPS,
                    title: { text: names.records ?? 'Records' },
                    labels: {
                        formatter: (value) => formatCount(value),
                    },
                },
                {
                    seriesName: names.rate ?? 'Rejection rate',
                    opposite: true,
                    min: 0,
                    max: AXIS_STEPS * rateStep,
                    tickAmount: AXIS_STEPS,
                    title: { text: '%' },
                    labels: {
                        formatter: (value) =>
                            formatShare(value, undefined, { dropZeroFraction: true }),
                    },
                },
            ],
            colors: COLORS,
            dataLabels: { enabled: false },
            legend: {
                show: true,
                position: 'top',
                horizontalAlign: 'left',
                fontSize: '12px',
            },
            grid: {
                strokeDashArray: 4,
            },
            tooltip: {
                shared: true,
                intersect: false,
                y: {
                    formatter: (value, { seriesIndex }) => {
                        if (value === null || value === undefined) {
                            return '–';
                        }

                        return seriesIndex === 2 ? formatShare(value) : formatCount(value);
                    },
                },
            },
        });

        if (generation !== this._renderGeneration || !this.hasChartTarget) {
            return;
        }

        if (this.chartInstance) {
            this.chartInstance.updateOptions(options, true, true);
        } else {
            this.chartInstance = new ApexCharts(this.chartTarget, options);
            await this.chartInstance.render();
        }
    }

    openDetails(event) {
        if (!this.urlValue || event?.target?.closest?.('.apexcharts-legend')) {
            return;
        }

        window.location.assign(this.urlValue);
    }
}
