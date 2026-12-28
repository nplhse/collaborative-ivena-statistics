import { Controller } from '@hotwired/stimulus';
import { applyChartNonce, loadApexCharts } from 'app/lib/load-apexcharts';

// ApexCharts also passes the names of the categories of a horizontal bar chart.
const formatCount = (value) =>
    typeof value === 'number'
        ? Math.round(value).toLocaleString(document.documentElement.lang)
        : value;

/**
 * Bar chart of the encounter overview (#1055).
 *
 * @param {{categories: string[], series: {name: string, data: number[], color?: string}[], stacked?: boolean, horizontal?: boolean, colors?: string[]}} chart
 * @returns {Record<string, unknown>}
 */
export function buildEncounterChartOptions(chart) {
    if (chart.type === 'boxPlot') {
        return buildBoxPlotOptions(chart);
    }

    const series = chart.series ?? [];
    const distributed =
        series.length === 1 && Array.isArray(chart.colors) && chart.colors.length > 0;

    return {
        chart: {
            type: 'bar',
            height: Math.max(
                220,
                (chart.horizontal ? 34 : 0) * (chart.categories ?? []).length + 80,
            ),
            stacked: Boolean(chart.stacked),
            toolbar: { show: false },
            zoom: { enabled: false },
            fontFamily: 'inherit',
            background: 'transparent',
            animations: { enabled: false },
        },
        plotOptions: {
            bar: {
                horizontal: Boolean(chart.horizontal),
                distributed,
                borderRadius: 3,
                borderRadiusWhenStacked: 'last',
            },
        },
        series: series.map((serie) => ({ name: serie.name, data: serie.data })),
        colors: distributed ? chart.colors : series.map((serie) => serie.color).filter(Boolean),
        dataLabels: { enabled: false },
        legend: {
            show: series.length > 1,
            position: 'top',
            horizontalAlign: 'left',
            fontSize: '12px',
        },
        xaxis: {
            categories: chart.categories ?? [],
            title: { text: '' },
            ...(chart.horizontal ? { labels: { formatter: formatCount } } : {}),
        },
        yaxis: {
            title: { text: '' },
            labels: { formatter: formatCount },
        },
        grid: {
            strokeDashArray: 4,
        },
        tooltip: { shared: true, intersect: false },
    };
}

/**
 * Horizontal box plot (#1055): one box per MTS category, y = [P10, Q1, median, Q3, P90] in minutes.
 * Whiskers are P10 and P90, never minimum and maximum (single visits).
 *
 * @param {{series: {name: string, data: {x: string, y: number[]}[]}[], unit?: string, max?: number, tooltips?: string[][]}} chart
 *     max: end of the time axis, else ApexCharts chooses it; tooltips: translated lines per box, without markup, else
 *     ApexCharts names the whiskers minimum and maximum
 * @returns {Record<string, unknown>}
 */
export function buildBoxPlotOptions(chart) {
    const series = chart.series ?? [];
    const rows = series[0]?.data?.length ?? 0;
    const round = (value) => (typeof value === 'number' ? Math.round(value * 10) / 10 : value);

    return {
        chart: {
            type: 'boxPlot',
            // The accessible name; ApexCharts builds an English one otherwise.
            accessibility: { description: series[0]?.name },
            height: Math.max(180, 44 * rows + 70),
            toolbar: { show: false },
            zoom: { enabled: false },
            fontFamily: 'inherit',
            background: 'transparent',
            animations: { enabled: false },
        },
        plotOptions: {
            bar: { horizontal: true, barHeight: '55%' },
            boxPlot: { colors: { upper: '#4299e1', lower: '#a5c8f0' } },
        },
        series: series.map((serie) => ({ name: serie.name, type: 'boxPlot', data: serie.data })),
        dataLabels: { enabled: false },
        legend: { show: false },
        xaxis: {
            // The unit is in the title: next to each number the labels overlap in a narrow chart.
            title: { text: chart.unit ?? '' },
            tickAmount: 4,
            labels: { formatter: round },
            ...(chart.max ? { min: 0, max: chart.max } : {}),
        },
        yaxis: { title: { text: '' } },
        grid: {
            strokeDashArray: 4,
        },
        tooltip: {
            shared: false,
            y: { formatter: round },
            ...(chart.tooltips
                ? {
                      custom: ({ dataPointIndex }) =>
                          `<div class="px-2 py-1">${chart.tooltips[dataPointIndex].join('<br>')}</div>`,
                  }
                : {}),
        },
    };
}

/* stimulusFetch: 'lazy' */
export default class extends Controller {
    static values = { chart: Object };

    connect() {
        this.chartInstance = null;
        this._generation = (this._generation ?? 0) + 1;
        void this.render(this._generation);
    }

    disconnect() {
        this._generation = (this._generation ?? 0) + 1;
        if (this.chartInstance) {
            this.chartInstance.destroy();
            this.chartInstance = null;
        }
    }

    async render(generation) {
        const ApexCharts = await loadApexCharts();
        if (generation !== this._generation) {
            return;
        }
        this.chartInstance = new ApexCharts(
            this.element,
            applyChartNonce(buildEncounterChartOptions(this.chartValue)),
        );
        await this.chartInstance.render();
    }
}
