import { escapeHtml } from './escapeHtml.js';

/**
 * Tooltip of a hospital pin on the hospital population map. Leaflet writes tooltip strings as markup,
 * so every value is escaped.
 *
 * @param {{ name?: string, careLevel?: string|null, location?: string|null, beds?: number|null }} marker
 * @param {{ tier: string, location: string, beds: string }} labels
 * @returns {string}
 */
export function hospitalPopulationTooltipContent(marker, labels) {
    const tier = marker.careLevel ?? 'n/a';
    const location = marker.location ?? 'n/a';

    return [
        `<strong>${escapeHtml(marker.name ?? '')}</strong>`,
        `${escapeHtml(labels.tier)}: ${escapeHtml(tier)}`,
        `${escapeHtml(labels.location)}: ${escapeHtml(location)}`,
        `${escapeHtml(labels.beds)}: ${escapeHtml(marker.beds ?? 0)}`,
    ].join('<br/>');
}
