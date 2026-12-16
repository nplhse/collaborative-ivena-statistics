import { escapeHtml } from '../js/geo-map/escapeHtml.js';

// Text values (weekday, time bucket, side labels, withheld-cell texts) are escaped before they go into the
// tooltip's innerHTML (#2511). The labels come from translations and admin-maintained names today.
const text = (value) => (value ? escapeHtml(value) : '');

export function buildHeatmapTooltipContent(
    {
        weekday,
        bucket,
        primaryLabel,
        comparisonLabel,
        primaryShare,
        comparisonShare,
        delta,
        primarySuppressed = null,
        comparisonSuppressed = null,
    },
    { formatPercent, formatDelta },
) {
    const deltaClass = delta > 0 ? 'text-danger' : delta < 0 ? 'text-success' : 'text-secondary';
    // #1858: a hidden side shows its text, and the difference is left out.
    // #1788: a side without cases has no share (null) and shows a dash.
    const shareText = (value) => (value === null ? '—' : `${formatPercent(value)}%`);
    const primaryText = text(primarySuppressed) || shareText(primaryShare);
    const comparisonText = text(comparisonSuppressed) || shareText(comparisonShare);
    const deltaLine =
        primarySuppressed || comparisonSuppressed || delta === null
            ? `<div class="fw-bold mt-1 text-secondary">Δ —</div>`
            : `<div class="fw-bold mt-1 ${deltaClass}">Δ ${formatDelta(delta)}%</div>`;

    return (
        '' +
        `<div class="fw-medium mb-1">${text(weekday)} · ${text(bucket)}</div>` +
        `<div class="small text-secondary">${text(primaryLabel)}: ${primaryText}</div>` +
        `<div class="small text-secondary">${text(comparisonLabel)}: ${comparisonText}</div>` +
        deltaLine
    );
}
