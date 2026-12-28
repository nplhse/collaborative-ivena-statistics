// ApexCharts 8 passes the point number to `tooltip.x.formatter` of line charts, so the tooltip title is read from
// the categories (#3032). Run with `npm run test:js`.
import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import { buildAnalysisChartOptions } from '../../../assets/lib/build-analysis-chart-options.js';
import { categoryTooltipTitle } from '../../../assets/lib/chart-tooltip-title.js';

describe('chart tooltip title', () => {
    it('reads the category of the hovered point, not the point number', () => {
        const title = categoryTooltipTitle(
            ['2025-01', '2025-02', '2025-03'],
            (category) => `[${category}]`,
        );

        assert.equal(title(2, { dataPointIndex: 1 }), '[2025-02]');
    });

    it('keeps the value when no point index is given', () => {
        const title = categoryTooltipTitle(['2025-01'], (category) => `[${category}]`);

        assert.equal(title('2025-01'), '[2025-01]');
    });

    it('shows the category in the tooltip of an explorer line chart', () => {
        const options = buildAnalysisChartOptions({
            chartType: 'line',
            labels: ['Jan', 'St. Anna & Co'],
            values: [12, 15],
        });

        assert.equal(options.tooltip.x.formatter(2, { dataPointIndex: 1 }), 'St. Anna &amp; Co');
    });
});
