import { Controller } from '@hotwired/stimulus';
import { applyChartNonce, loadApexCharts } from '../lib/load-apexcharts.js';

/**
 * Small donut next to a tool's data pool table (#1402): one segment per status, the total in the middle.
 * Rendered by `@Shared/tools/_status_card.html.twig`.
 */
/* stimulusFetch: 'lazy' */
export default class extends Controller {
    static values = {
        segments: Array,
        totalLabel: String,
    };

    async connect() {
        const ApexCharts = await loadApexCharts();
        if (!this.element.isConnected) {
            return;
        }

        const segments = this.segmentsValue;
        this.chart = new ApexCharts(
            this.element,
            applyChartNonce({
                chart: {
                    type: 'donut',
                    height: 150,
                    fontFamily: 'inherit',
                    animations: { enabled: false },
                },
                series: segments.map((segment) => segment.value),
                labels: segments.map((segment) => segment.label),
                colors: segments.map((segment) => segment.color),
                legend: { show: false },
                dataLabels: { enabled: false },
                stroke: { width: 1 },
                plotOptions: {
                    pie: {
                        donut: {
                            size: '68%',
                            labels: {
                                show: true,
                                name: { show: true, fontSize: '11px', offsetY: 22 },
                                value: {
                                    show: true,
                                    fontSize: '20px',
                                    fontWeight: 600,
                                    offsetY: -12,
                                },
                                total: {
                                    show: true,
                                    showAlways: true,
                                    label: this.totalLabelValue,
                                    fontSize: '11px',
                                },
                            },
                        },
                    },
                },
                tooltip: { y: { formatter: (value) => String(value) } },
            }),
        );
        await this.chart.render();
    }

    disconnect() {
        this.chart?.destroy();
        this.chart = null;
    }
}
