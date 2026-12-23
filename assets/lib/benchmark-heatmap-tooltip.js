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
    { formatPercent, formatDelta, notApplicableLabel, hiddenLabel },
) {
    const deltaClass = delta > 0 ? 'text-danger' : delta < 0 ? 'text-success' : 'text-secondary';
    // #1858, #2996: a hidden side shows its text, and the difference is hidden as well.
    // #1788, #2996: a side without cases has no share (null), so share and difference are not applicable.
    const shareText = (value) => (value === null ? text(notApplicableLabel) : formatPercent(value));
    const primaryText = text(primarySuppressed) || shareText(primaryShare);
    const comparisonText = text(comparisonSuppressed) || shareText(comparisonShare);
    let deltaText = delta === null ? text(notApplicableLabel) : formatDelta(delta);
    if (primarySuppressed || comparisonSuppressed) {
        deltaText = text(hiddenLabel);
    }

    return (
        '' +
        `<div class="fw-medium mb-1">${text(weekday)} · ${text(bucket)}</div>` +
        `<div class="small text-secondary">${text(primaryLabel)}: ${primaryText}</div>` +
        `<div class="small text-secondary">${text(comparisonLabel)}: ${comparisonText}</div>` +
        `<div class="fw-bold mt-1 ${deltaClass}">Δ ${deltaText}</div>`
    );
}
